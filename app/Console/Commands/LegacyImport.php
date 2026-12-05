<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * One-off import of the old Maksab (Foodyman, Laravel 8) production data into this install.
 *
 *   php artisan legacy:import                 # refuses in production without --wipe
 *   php artisan legacy:import --wipe          # required when APP_ENV=production
 *
 * Source: the `legacy` connection (config/database.php, LEGACY_DB_*), a restored dump of the old
 * database; it is only read. Target: the default connection, a copy of the live v3 database.
 *
 * The run is truncate-and-load, so it can be repeated against a fresh copy until the numbers in the
 * closing report are right; the real cutover is the same command against the final dump. Test data
 * in the target (customers, stores, items, orders, zones...) is wiped first; settings, admins,
 * modules, gateways and templates are kept. Legacy ids are kept everywhere (users, vendors = the
 * seller's user id, delivery men = the driver's user id, stores = shop id, items and add-ons =
 * product id, orders...) so any row can be traced back.
 *
 * Decisions taken with the product owner (2026-12-05): everything goes into one new `food` module;
 * Arabic is the default language (base columns), English goes to `translations`; only delivered
 * and canceled orders move; gifts, Zajil, meals, saved cards and login tokens do not.
 */
class LegacyImport extends Command
{
    protected $signature = 'legacy:import
        {--wipe : Confirm wiping target test data (required when APP_ENV=production)}
        {--report= : Where to write the JSON report (default storage/app/legacy-import/report-<time>.json)}';

    protected $description = 'Import the old Maksab (Foodyman) data into this install (wipes test data first)';

    private const REQUIRED_MIGRATIONS = [
        '2026_12_05_000001_widen_money_columns_to_three_decimals',
        '2026_12_05_000002_prepare_schema_for_legacy_import',
    ];

    /** Rows owned by test stores/customers; emptied before loading. */
    private const WIPE_TABLES = [
        'account_transactions', 'add_ons', 'addon_categories', 'advertisements', 'banners',
        'campaign_store', 'campaigns', 'carts', 'cash_backs', 'categories', 'conversations',
        'coupons', 'customer_addresses', 'd_m_reviews', 'delivery_man_wallets', 'delivery_men',
        'delivery_rule_module', 'delivery_rules', 'disbursement_withdrawal_methods',
        'ecommerce_item_details', 'eta_configuration_module', 'eta_configurations', 'expenses',
        'flash_sale_items', 'flash_sales', 'guests', 'item_campaigns', 'item_tag', 'items',
        'loyalty_point_transactions', 'messages', 'module_zone', 'oauth_access_tokens',
        'oauth_refresh_tokens', 'order_delivery_histories', 'order_details', 'order_edit_logs',
        'order_payments', 'order_references', 'order_transactions', 'orders', 'payment_requests',
        'pharmacy_item_details', 'provide_d_m_earnings', 'recent_searches', 'refunds', 'reviews',
        'search_logs', 'store_configs', 'store_schedule', 'store_wallets', 'stores',
        'temp_products', 'user_infos', 'user_notifications', 'users', 'vendor_employees', 'vendors',
        'visitor_logs', 'wallet_payments', 'wallet_transactions', 'wishlists', 'withdraw_requests',
        'zones',
    ];

    /** translations/storages also hold settings rows; only these owners are cleared. */
    private const WIPE_MODEL_TYPES = [
        'App\Models\AddOn', 'App\Models\Advertisement', 'App\Models\Banner', 'App\Models\Campaign',
        'App\Models\Category', 'App\Models\Coupon', 'App\Models\DeliveryMan', 'App\Models\FlashSale',
        'App\Models\Item', 'App\Models\ItemCampaign', 'App\Models\Store', 'App\Models\TempProduct',
        'App\Models\User', 'App\Models\Vendor', 'App\Models\Zone', 'App\Models\Brand',
    ];

    private const DAYS = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];

    private const ORDER_STATUS_COLUMN = [
        'new' => 'pending', 'accepted' => 'accepted', 'cooking' => 'processing', 'ready' => 'handover',
        'on_a_way' => 'picked_up', 'delivered' => 'delivered', 'canceled' => 'canceled',
    ];

    private Connection $legacy;

    private int $moduleId;

    private string $now;

    /** @var array<string, array<int, mixed>> problems worth a human look, keyed by kind */
    private array $exceptions = [];

    /** @var array<string, int|float|string> */
    private array $counts = [];

    /** @var array<int, int> ids of the zones imported */
    private array $zoneIds = [];

    public function handle(): int
    {
        $this->legacy = DB::connection('legacy');
        $this->now = now()->toDateTimeString();

        if (! $this->preflight()) {
            return self::FAILURE;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $this->step('wipe test data', fn () => $this->wipe());
            $this->step('zones', fn () => $this->importZones());
            $this->step('food module, delivery rules, ETA', fn () => $this->createFoodModule());
            $this->step('customers', fn () => $this->importCustomers());
            $this->step('vendors', fn () => $this->importVendors());
            $this->step('stores', fn () => $this->importStores());
            $this->step('categories', fn () => $this->importCategories());
            $this->step('add-ons', fn () => $this->importAddOns());
            $this->step('items', fn () => $this->importItems());
            $this->step('addresses', fn () => $this->importAddresses());
            $this->step('delivery men', fn () => $this->importDeliveryMen());
            $this->step('orders', fn () => $this->importOrders());
            $this->step('order details', fn () => $this->importOrderDetails());
            $this->step('wallet balances', fn () => $this->importWallets());
            $this->step('reviews and ratings', fn () => $this->importReviews());
            $this->step('counters', fn () => $this->finalize());
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->report();

        return self::SUCCESS;
    }

    private function preflight(): bool
    {
        try {
            $this->legacy->getPdo();
        } catch (\Throwable $e) {
            $this->error('Cannot reach the legacy database (LEGACY_DB_*): '.$e->getMessage());

            return false;
        }

        $ran = DB::table('migrations')->whereIn('migration', self::REQUIRED_MIGRATIONS)->pluck('migration')->all();
        if ($missing = array_diff(self::REQUIRED_MIGRATIONS, $ran)) {
            $this->error('Run `php artisan migrate` first; missing: '.implode(', ', $missing));

            return false;
        }

        if (app()->environment('production') && ! $this->option('wipe')) {
            $this->error('This wipes customers, stores, items, orders and zones. Re-run with --wipe to confirm.');

            return false;
        }

        $this->line(sprintf(
            'Source: %s.%s  →  Target: %s.%s',
            $this->legacy->getConfig('host'), $this->legacy->getDatabaseName(),
            DB::connection()->getConfig('host'), DB::connection()->getDatabaseName()
        ));

        return true;
    }

    private function step(string $label, callable $fn): void
    {
        $started = microtime(true);
        $this->output->write(str_pad("  {$label} ", 42, '.'));
        $fn();
        $this->line(sprintf(' done (%.1fs)', microtime(true) - $started));
    }

    // ---------------------------------------------------------------- wipe

    private function wipe(): void
    {
        foreach (self::WIPE_TABLES as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        DB::table('translations')->whereIn('translationable_type', self::WIPE_MODEL_TYPES)->delete();
        DB::table('storages')->whereIn('data_type', self::WIPE_MODEL_TYPES)->delete();
        DB::table('modules')->where('module_type', 'food')->where('slug', 'food')->delete();
    }

    // ---------------------------------------------------------------- zones & module

    private function importZones(): void
    {
        $zones = $this->legacy->table('zones')->whereNull('deleted_at')
            ->selectRaw('id, name, status, ST_AsText(coordinates) AS wkt, created_at, updated_at')
            ->orderBy('id')->get();

        // The busiest zone (most saved addresses) becomes the default the apps fall back to.
        $default = $this->legacy->table('user_addresses as a')
            ->join('zones as z', fn ($j) => $j->whereNull('z.deleted_at'))
            ->whereRaw("JSON_VALID(a.location) AND ST_Contains(z.coordinates, ST_GeomFromText(CONCAT('POINT(', JSON_EXTRACT(a.location, '$[1]'), ' ', JSON_EXTRACT(a.location, '$[0]'), ')')))")
            ->groupBy('z.id')->orderByRaw('COUNT(*) DESC')->value('z.id');

        foreach ($zones as $zone) {
            DB::table('zones')->insert([
                'id' => $zone->id,
                'name' => $zone->name,
                'display_name' => $zone->name,
                'coordinates' => DB::raw('ST_GeomFromText('.DB::getPdo()->quote($zone->wkt).')'),
                'status' => 1,
                'store_wise_topic' => "zone_{$zone->id}_store",
                'customer_wise_topic' => "zone_{$zone->id}_customer",
                'deliveryman_wise_topic' => "zone_{$zone->id}_delivery_man",
                'rider_wise_topic' => "zone_{$zone->id}_rider",
                'cash_on_delivery' => 0,
                'digital_payment' => 1,
                'offline_payment' => 0,
                'is_default' => (int) ($zone->id == $default),
                'created_at' => $zone->created_at ?? $this->now,
                'updated_at' => $zone->updated_at ?? $this->now,
            ]);
            $this->zoneIds[] = (int) $zone->id;
        }

        $this->counts['zones'] = count($zones);
        $this->counts['default_zone'] = (string) $zones->firstWhere('id', $default)?->name;
    }

    private function createFoodModule(): void
    {
        $template = DB::table('modules')->orderBy('id')->first();

        $this->moduleId = DB::table('modules')->insertGetId([
            'module_name' => 'مكسب',
            'module_type' => 'food',
            'slug' => 'food',
            'thumbnail' => $template?->thumbnail,
            'icon' => $template?->icon,
            'theme_id' => 1,
            'status' => 1,
            'all_zone_service' => 0,
            'description' => null,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);
        DB::table('translations')->insert([
            'translationable_type' => 'App\Models\Module', 'translationable_id' => $this->moduleId,
            'locale' => 'en', 'key' => 'module_name', 'value' => 'Maksab',
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);

        // The grocery demo module stays for later use but is switched off.
        DB::table('modules')->where('id', '!=', $this->moduleId)->where('module_type', '!=', 'parcel')->update(['status' => 0]);

        // Legacy pricing was per shop; the typical approved shop charged 0.100 + 0.050/km.
        [$base, $perKm] = $this->typicalShopPricing();

        foreach ($this->zoneIds as $zoneId) {
            DB::table('module_zone')->insert([
                'module_id' => $this->moduleId, 'zone_id' => $zoneId,
                'delivery_charge_type' => 'distance', 'per_km_shipping_charge' => $perKm,
                'minimum_shipping_charge' => $base, 'maximum_shipping_charge' => null,
                'maximum_cod_order_amount' => null,
            ]);

            $ruleId = DB::table('delivery_rules')->insertGetId([
                'zone_id' => $zoneId, 'module_id' => $this->moduleId, 'name' => "Zone {$zoneId} — Food",
                'pricing_method' => 'distance_wise', 'minimum_delivery_charge' => $base,
                'per_km_charge' => $perKm, 'maximum_delivery_charge' => null, 'status' => 1,
                'weight_charge_status' => 0, 'dimension_charge_status' => 0,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            DB::table('delivery_rule_module')->insert([
                'delivery_rule_id' => $ruleId, 'module_id' => $this->moduleId,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);

            $etaId = DB::table('eta_configurations')->insertGetId([
                'name' => "Zone {$zoneId}", 'zone_id' => $zoneId, 'calculation_method' => 'distance_based',
                'minimum_delivery_time' => 20, 'preparation_buffer' => 10, 'transit_buffer' => 5,
                'time_gap' => 10, 'status' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            DB::table('eta_configuration_module')->insert([
                'eta_configuration_id' => $etaId, 'module_id' => $this->moduleId,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }

        $this->counts['delivery_base_charge'] = $base;
        $this->counts['delivery_per_km_charge'] = $perKm;
    }

    /** @return array{0: float, 1: float} median base charge and per-km charge of approved shops */
    private function typicalShopPricing(): array
    {
        $median = function (string $column): float {
            $values = $this->legacy->table('shops')->where('status', 'approved')->whereNull('deleted_at')
                ->orderBy($column)->pluck($column)->map(fn ($v) => (float) $v)->values();

            return $values->isEmpty() ? 0.0 : round($values[intdiv($values->count(), 2)], 3);
        };

        return [$median('price'), $median('price_per_km')];
    }

    // ---------------------------------------------------------------- people

    private function importCustomers(): void
    {
        $google = $this->legacy->table('social_providers')->whereNull('deleted_at')
            ->where('provider', 'google')->pluck('provider_id', 'user_id');
        $active = array_flip(array_merge(
            $this->legacy->table('orders')->distinct()->pluck('user_id')->filter()->all(),
            $this->legacy->table('wallets')->where('price', '>', 0)->pluck('user_id')->all(),
        ));
        $seenPhones = [];
        $rows = [];
        $skipped = 0;

        foreach ($this->legacy->table('users')->where('app_type', 'customer')->whereNull('deleted_at')->orderBy('id')->cursor() as $u) {
            $hasPassword = filled($u->password);
            $googleId = $google[$u->id] ?? null;
            $phone = $this->phone($u->phone, 'customer', $u->id);

            if (! $hasPassword && ! $googleId && ! $phone && ! isset($active[$u->id])) {
                $skipped++;

                continue;
            }
            if ($phone && isset($seenPhones[$phone])) {
                $this->exceptions['duplicate_customer_phone'][] = ['user_id' => $u->id, 'phone' => $phone, 'kept_on' => $seenPhones[$phone]];
                $phone = null;
            }
            if ($phone) {
                $seenPhones[$phone] = $u->id;
            }

            $rows[] = [
                'id' => $u->id,
                'f_name' => Str::limit(trim((string) $u->firstname), 97, '') ?: null,
                'l_name' => Str::limit(trim((string) $u->lastname), 97, '') ?: null,
                'phone' => $phone,
                'email' => filled($u->email) ? strtolower(trim($u->email)) : null,
                'image' => $this->legacyImageName($u->img),
                'is_phone_verified' => (int) filled($u->phone_verified_at),
                'is_email_verified' => (int) filled($u->email_verified_at),
                'email_verified_at' => $u->email_verified_at,
                'password' => $hasPassword ? $u->password : null,
                'cm_firebase_token' => Str::limit((string) ($u->firebase_customer_token ?: $u->firebase_token), 250, '') ?: null,
                'status' => (int) $u->active,
                'login_medium' => $googleId ? 'google' : 'manual',
                'social_id' => $googleId,
                'ref_code' => filled($u->my_referral) ? Str::limit($u->my_referral, 10, '') : null,
                'wallet_balance' => 0,
                'loyalty_point' => 0,
                'order_count' => 0,
                'current_language_key' => 'ar',
                'created_at' => $u->created_at,
                'updated_at' => $u->updated_at,
            ];
        }

        $this->insertChunked('users', $rows);
        $this->counts['customers'] = count($rows);
        $this->counts['customers_skipped_no_login'] = $skipped;
    }

    private function importVendors(): void
    {
        $owners = $this->legacy->table('users')
            ->whereIn('id', $this->legacy->table('shops')->whereNull('deleted_at')->select('user_id'))
            ->orderBy('id')->get();
        $seenPhones = [];
        $rows = [];

        foreach ($owners as $u) {
            $phone = $this->phone($u->phone, 'vendor', $u->id);
            if ($phone && isset($seenPhones[$phone])) {
                $phone = null;
            }
            if ($phone) {
                $seenPhones[$phone] = true;
            }
            if (blank($u->password)) {
                $this->exceptions['vendor_without_password'][] = ['vendor_id' => $u->id, 'email' => $u->email];
            }

            $rows[] = [
                'id' => $u->id,
                'f_name' => Str::limit(trim((string) $u->firstname) ?: (string) $u->email, 97, ''),
                'l_name' => Str::limit(trim((string) $u->lastname), 97, '') ?: null,
                'phone' => $phone,
                'email' => strtolower(trim($u->email)),
                'email_verified_at' => $u->email_verified_at,
                // Someone without a password signs in through "forgot password"; this hash opens nothing.
                'password' => filled($u->password) ? $u->password : Hash::make(Str::random(40)),
                'image' => $this->legacyImageName($u->img),
                'status' => (int) $u->active,
                'firebase_token' => Str::limit((string) $u->firebase_tajer_token, 250, '') ?: null,
                'created_at' => $u->created_at,
                'updated_at' => $u->updated_at,
            ];
            DB::table('store_wallets')->insert(['vendor_id' => $u->id, 'created_at' => $this->now, 'updated_at' => $this->now]);
        }

        $this->insertChunked('vendors', $rows);
        $this->counts['vendors'] = count($rows);
    }

    private function importDeliveryMen(): void
    {
        $driverRole = $this->legacy->table('roles')->where('name', 'deliveryman')->value('id');
        $zones = $this->legacy->table('delivery_man_zone')->orderBy('id')->pluck('zone_id', 'user_id');
        $drivers = $this->legacy->table('users')->whereNull('deleted_at')
            ->whereIn('id', $this->legacy->table('model_has_roles')->where('role_id', $driverRole)->select('model_id'))
            ->orderBy('id')->get();
        $seenPhones = [];
        $count = 0;

        foreach ($drivers as $u) {
            $phone = $this->phone($u->phone, 'delivery_man', $u->id);
            if (! $phone || isset($seenPhones[$phone])) {
                $this->exceptions['delivery_man_skipped'][] = ['user_id' => $u->id, 'phone' => $u->phone, 'reason' => $phone ? 'duplicate phone' : 'no usable phone'];

                continue;
            }
            $seenPhones[$phone] = true;
            $zoneId = $zones[$u->id] ?? null;

            DB::table('delivery_men')->insert([
                'id' => $u->id,
                'f_name' => Str::limit(trim((string) $u->firstname), 97, '') ?: null,
                'l_name' => Str::limit(trim((string) $u->lastname), 97, '') ?: null,
                'phone' => $phone,
                'email' => filled($u->email) ? strtolower(trim($u->email)) : null,
                'identity_image' => '[]',
                'image' => $this->legacyImageName($u->img),
                'password' => filled($u->password) ? $u->password : Hash::make(Str::random(40)),
                'fcm_token' => Str::limit((string) $u->firebase_driver_token, 250, '') ?: null,
                'zone_id' => in_array((int) $zoneId, $this->zoneIds, true) ? $zoneId : null,
                'status' => (int) $u->active,
                'active' => 1,
                'earning' => 1,
                'type' => 'zone_wise',
                'application_status' => 'approved',
                'is_delivery' => 1,
                'is_ride' => 0,
                'created_at' => $u->created_at,
                'updated_at' => $u->updated_at,
            ]);
            DB::table('delivery_man_wallets')->insert(['delivery_man_id' => $u->id, 'created_at' => $this->now, 'updated_at' => $this->now]);
            $count++;
        }

        $this->counts['delivery_men'] = $count;
    }

    // ---------------------------------------------------------------- stores & catalog

    private function importStores(): void
    {
        $vendorIds = DB::table('vendors')->pluck('id')->flip();
        $vendorPhones = DB::table('vendors')->pluck('phone', 'id');
        $translations = $this->translations('shop_translations', 'shop_id', ['title', 'description', 'address']);
        $shopZones = $this->legacy->table('shop_zone')->orderBy('id')->get()->groupBy('shop_id');
        $hours = $this->legacy->table('shop_working_days')->whereNull('deleted_at')->get()->groupBy('shop_id');
        $count = 0;

        foreach ($this->legacy->table('shops')->whereNull('deleted_at')->orderBy('id')->cursor() as $s) {
            if (! isset($vendorIds[$s->user_id])) {
                $this->exceptions['store_without_owner'][] = ['shop_id' => $s->id];

                continue;
            }
            [$name, $nameEn] = $this->arabicFirst($translations[$s->id] ?? [], 'title', "Store {$s->id}", 'store', $s->id);
            $address = $translations[$s->id]['ar']['address'] ?? $translations[$s->id]['en']['address'] ?? null;
            $zoneId = $this->zoneForShop($s, $shopZones[$s->id] ?? collect());
            $time = json_decode((string) $s->delivery_time, true) ?: [];

            DB::table('stores')->insert([
                'id' => $s->id,
                'name' => $name,
                'phone' => $this->phone($s->phone, 'store', $s->id) ?? $vendorPhones[$s->user_id] ?? '',
                'email' => null,
                'logo' => $this->legacyImageName($s->logo_img),
                'cover_photo' => $this->legacyImageName($s->background_img),
                'latitude' => $s->lat,
                'longitude' => $s->lng,
                'address' => $address,
                'minimum_order' => (float) $s->min_amount,
                'comission' => (float) $s->percentage,
                'tax' => (float) $s->tax,
                'vendor_id' => $s->user_id,
                'zone_id' => $zoneId,
                'module_id' => $this->moduleId,
                'status' => (int) ($s->status === 'approved'),
                'active' => 1,
                'delivery' => 1,
                'take_away' => 1,
                'schedule_order' => 0,
                'self_delivery_system' => 0,
                'reviews_section' => 1,
                'item_section' => 1,
                'pos_system' => 0,
                'veg' => 1,
                'non_veg' => 1,
                'free_delivery' => 0,
                'minimum_shipping_charge' => (float) $s->price,
                'per_km_shipping_charge' => (float) $s->price_per_km,
                'delivery_time' => isset($time['from'], $time['to']) ? "{$time['from']}-{$time['to']} min" : '30-60 min',
                'slug' => $this->slug($s->slug ?: $nameEn, 'store', $s->id),
                'store_business_model' => 'commission',
                'off_day' => ' ',
                'created_at' => $s->created_at,
                'updated_at' => $s->updated_at,
            ]);

            $this->storeSchedule((int) $s->id, $hours[$s->id] ?? collect());
            DB::table('store_configs')->insert(['store_id' => $s->id, 'created_at' => $this->now, 'updated_at' => $this->now]);
            $this->translate('App\Models\Store', $s->id, ['name' => $nameEn, 'address' => $translations[$s->id]['en']['address'] ?? null]);
            $this->storages('App\Models\Store', $s->id, ['logo' => $s->logo_img, 'cover_photo' => $s->background_img]);
            $count++;
        }

        $this->counts['stores'] = $count;
    }

    private function storeSchedule(int $storeId, $days): void
    {
        $rows = [];
        foreach ($days->where('disabled', 0) as $day) {
            [$open, $close] = [$this->clock($day->from), $this->clock($day->to)];
            if ($open === $close) {
                [$open, $close] = ['00:00:00', '23:59:00'];
            }
            $rows[] = ['store_id' => $storeId, 'day' => self::DAYS[$day->day], 'opening_time' => $open, 'closing_time' => $close, 'created_at' => $this->now, 'updated_at' => $this->now];
        }

        // A shop that never set hours was open all day in the old app.
        if ($days->isEmpty()) {
            foreach (self::DAYS as $dayNumber) {
                $rows[] = ['store_id' => $storeId, 'day' => $dayNumber, 'opening_time' => '00:00:00', 'closing_time' => '23:59:00', 'created_at' => $this->now, 'updated_at' => $this->now];
            }
        }

        DB::table('store_schedule')->insert($rows);
    }

    private function importCategories(): void
    {
        $translations = $this->translations('category_translations', 'category_id', ['title']);
        $categories = $this->legacy->table('categories')->whereNull('deleted_at')
            ->whereIn('type', [1, 9])->orderBy('id')->get();
        $ids = $categories->pluck('id')->flip();
        $count = 0;

        foreach ($categories as $c) {
            [$name, $nameEn] = $this->arabicFirst($translations[$c->id] ?? [], 'title', "Category {$c->id}", 'category', $c->id);
            $parent = ($c->parent_id && isset($ids[$c->parent_id])) ? (int) $c->parent_id : 0;

            DB::table('categories')->insert([
                'id' => $c->id,
                'name' => Str::limit($name, 188, ''),
                'image' => $this->legacyImageName($c->img) ?? 'def.png',
                'parent_id' => $parent,
                'position' => $parent ? 1 : 0,
                'status' => (int) $c->active,
                'priority' => 0,
                'module_id' => $this->moduleId,
                'slug' => $this->slug($c->slug ?: $nameEn, 'category', $c->id),
                'featured' => 0,
                'created_at' => $c->created_at,
                'updated_at' => $c->updated_at,
            ]);
            $this->translate('App\Models\Category', $c->id, ['name' => $nameEn]);
            $this->storages('App\Models\Category', $c->id, ['image' => $c->img]);
            $count++;
        }

        $this->counts['categories'] = $count;
    }

    private function importAddOns(): void
    {
        $translations = $this->translations('product_translations', 'product_id', ['title']);
        $storeIds = DB::table('stores')->pluck('id')->flip();
        $count = 0;

        $addons = $this->legacy->table('products as p')
            ->join('stocks as s', fn ($j) => $j->on('s.countable_id', '=', 'p.id')->where('s.countable_type', 'like', '%Product')->whereNull('s.deleted_at'))
            ->where('p.addon', 1)->whereNull('p.deleted_at')
            ->groupBy('p.id', 'p.shop_id', 'p.active', 'p.created_at', 'p.updated_at')
            ->selectRaw('p.id, p.shop_id, p.active, p.created_at, p.updated_at, MIN(s.price) AS price')
            ->get();

        foreach ($addons as $a) {
            if (! isset($storeIds[$a->shop_id])) {
                continue;
            }
            [$name, $nameEn] = $this->arabicFirst($translations[$a->id] ?? [], 'title', "Add-on {$a->id}", 'add_on', $a->id);

            DB::table('add_ons')->insert([
                'id' => $a->id, 'name' => Str::limit($name, 188, ''), 'price' => round((float) $a->price, 3),
                'store_id' => $a->shop_id, 'status' => (int) $a->active,
                'created_at' => $a->created_at, 'updated_at' => $a->updated_at,
            ]);
            $this->translate('App\Models\AddOn', $a->id, ['name' => $nameEn]);
            $count++;
        }

        $this->counts['add_ons'] = $count;
    }

    private function importItems(): void
    {
        $translations = $this->translations('product_translations', 'product_id', ['title', 'description']);
        $groupTitles = $this->translations('extra_group_translations', 'extra_group_id', ['title']);
        $storeIds = DB::table('stores')->pluck('id')->flip();
        $addonIds = DB::table('add_ons')->pluck('id')->flip();
        $categories = DB::table('categories')->pluck('parent_id', 'id');
        $galleries = $this->legacy->table('galleries')->where('loadable_type', 'App\Models\Product')
            ->orderBy('id')->get(['loadable_id', 'path'])->groupBy('loadable_id');

        // value labels per stock, e.g. [group id => "Large"]
        $stockValues = $this->legacy->table('stock_extras as se')
            ->join('extra_values as ev', 'ev.id', '=', 'se.extra_value_id')
            ->get(['se.stock_id', 'ev.extra_group_id', 'ev.value'])->groupBy('stock_id');
        $stockAddons = $this->legacy->table('stock_addons')->get()->groupBy('stock_id');
        $stocks = $this->legacy->table('stocks')->where('countable_type', 'like', '%Product')->whereNull('deleted_at')
            ->orderBy('id')->get()->groupBy('countable_id');
        $count = 0;

        foreach ($this->legacy->table('products')->where('addon', 0)->whereNull('deleted_at')->orderBy('id')->cursor() as $p) {
            if (! isset($storeIds[$p->shop_id]) || ! isset($stocks[$p->id])) {
                $this->exceptions['item_skipped'][] = ['product_id' => $p->id, 'reason' => isset($storeIds[$p->shop_id]) ? 'no stock rows' : 'store not imported'];

                continue;
            }
            [$name, $nameEn] = $this->arabicFirst($translations[$p->id] ?? [], 'title', "Item {$p->id}", 'item', $p->id);
            $productStocks = $stocks[$p->id];
            $base = round((float) $productStocks->min('price'), 3);
            $variations = $this->foodVariations($p->id, $productStocks, $stockValues, $groupTitles, $base);

            $images = collect([$p->img])->merge(($galleries[$p->id] ?? collect())->pluck('path'))
                ->map(fn ($url) => $this->legacyImageName($url))->filter()->unique()->values();
            $categoryId = isset($categories[$p->category_id]) ? (int) $p->category_id : null;
            $chain = [];
            if ($categoryId) {
                if ($parent = (int) $categories[$categoryId]) {
                    $chain[] = ['id' => (string) $parent, 'position' => 1];
                }
                $chain[] = ['id' => (string) $categoryId, 'position' => count($chain) + 1];
            }
            $addons = $productStocks->pluck('id')->flatMap(fn ($sid) => ($stockAddons[$sid] ?? collect())->pluck('addon_id'))
                ->filter(fn ($id) => isset($addonIds[$id]))->unique()->values()->map(fn ($id) => (int) $id)->all();

            DB::table('items')->insert([
                'id' => $p->id,
                'name' => $name,
                'description' => $translations[$p->id]['ar']['description'] ?? $translations[$p->id]['en']['description'] ?? null,
                'image' => $images->first(),
                'images' => json_encode($images->map(fn ($img) => ['img' => $img, 'storage' => 's3'])->all()),
                'category_id' => $chain ? (int) end($chain)['id'] : null,
                'category_ids' => json_encode($chain),
                'variations' => '[]',
                'food_variations' => json_encode($variations),
                'add_ons' => json_encode($addons),
                'attributes' => '[]',
                'choice_options' => '[]',
                'price' => $base,
                'tax' => 0,
                'tax_type' => 'percent',
                'discount' => 0,
                'discount_type' => 'percent',
                'available_time_starts' => '00:00:00',
                'available_time_ends' => '23:59:59',
                'veg' => (int) $p->vegetarian,
                'status' => (int) ($p->active && $p->status === 'published'),
                'store_id' => $p->shop_id,
                'module_id' => $this->moduleId,
                'stock' => max(0, (int) $productStocks->sum('quantity')),
                'maximum_cart_quantity' => $p->max_qty ?: null,
                'is_approved' => 1,
                'order_count' => 0,
                'avg_rating' => 0,
                'rating_count' => 0,
                'slug' => $this->slug($p->slug ?: $nameEn, 'item', $p->id),
                'created_at' => $p->created_at,
                'updated_at' => $p->updated_at,
            ]);
            $this->translate('App\Models\Item', $p->id, [
                'name' => $nameEn,
                'description' => $translations[$p->id]['en']['description'] ?? null,
            ]);
            if ($images->isNotEmpty()) {
                $this->storages('App\Models\Item', $p->id, ['image' => $images->first()]);
            } else {
                $this->exceptions['item_without_image'][] = $p->id;
            }
            $count++;
        }

        $this->counts['items'] = $count;
    }

    /**
     * Foodyman priced every option combination as its own stock; the food module prices a base plus
     * an amount per chosen value. With one option group (365 of 375 products) that is exact: the
     * base is the cheapest stock and each value adds its difference. With two groups it is only an
     * approximation, so those products are listed for a manual check.
     */
    private function foodVariations(int $productId, $productStocks, $stockValues, array $groupTitles, float $base): array
    {
        $groups = [];
        foreach ($productStocks as $stock) {
            $values = $stockValues[$stock->id] ?? collect();
            foreach ($values as $v) {
                $label = trim((string) $v->value);
                $delta = round((float) $stock->price - $base, 3);
                $current = $groups[$v->extra_group_id][$label] ?? null;
                $groups[$v->extra_group_id][$label] = $current === null ? $delta : min($current, $delta);
            }
        }

        if (count($groups) > 1) {
            $this->exceptions['item_with_multiple_option_groups'][] = $productId;
        }

        $variations = [];
        foreach ($groups as $groupId => $values) {
            [$title] = $this->arabicFirst($groupTitles[$groupId] ?? [], 'title', 'Option', null, null);
            $variations[] = [
                'name' => $title,
                'type' => 'single',
                'min' => 1,
                'max' => 1,
                'required' => 'on',
                'values' => collect($values)->map(fn ($price, $label) => ['label' => (string) $label, 'optionPrice' => (string) $price])->values()->all(),
            ];
        }

        return $variations;
    }

    // ---------------------------------------------------------------- addresses

    private function importAddresses(): void
    {
        $users = DB::table('users')->get(['id', 'phone', 'f_name', 'l_name'])->keyBy('id');
        $rows = [];
        $outside = 0;

        foreach ($this->legacy->table('user_addresses')->whereNull('deleted_at')->orderBy('id')->cursor() as $a) {
            $user = $users[$a->user_id] ?? null;
            $location = json_decode((string) $a->location, true);
            if (! $user || ! is_array($location) || count($location) < 2) {
                continue;
            }
            [$lat, $lng] = [(float) $location[0], (float) $location[1]];
            $zoneId = $this->zoneAt($lat, $lng, $inside);
            $outside += (int) ! $inside;
            $detail = json_decode((string) $a->address, true) ?: ['address' => $a->address];

            $rows[] = [
                'id' => $a->id,
                'user_id' => $a->user_id,
                'address_type' => $this->addressType($a->title),
                'contact_person_name' => trim("{$user->f_name} {$user->l_name}") ?: null,
                'contact_person_number' => (string) $user->phone,
                'address' => $detail['address'] ?? null,
                'latitude' => (string) $lat,
                'longitude' => (string) $lng,
                'zone_id' => $zoneId,
                'floor' => $detail['floor'] ?? null,
                'house' => $detail['house'] ?? null,
                'road' => $detail['office'] ?? null,
                'created_at' => $a->created_at,
                'updated_at' => $a->updated_at,
            ];
        }

        $this->insertChunked('customer_addresses', $rows);
        $this->counts['addresses'] = count($rows);
        $this->counts['addresses_outside_zones'] = $outside;
    }

    private function addressType(?string $title): string
    {
        $title = mb_strtolower(trim((string) $title));

        return match (true) {
            in_array($title, ['home', 'البيت', 'المنزل', 'بيت', 'منزل'], true) => 'home',
            in_array($title, ['office', 'work', 'العمل', 'المكتب', 'مكتب'], true) => 'office',
            default => 'others',
        };
    }

    // ---------------------------------------------------------------- orders

    private function importOrders(): void
    {
        $users = DB::table('users')->pluck('email', 'id');
        $stores = DB::table('stores')->pluck('zone_id', 'id');
        $drivers = DB::table('delivery_men')->pluck('id')->flip();
        $histories = $this->legacy->table('order_status_histories')->orderBy('id')->get(['order_id', 'status', 'started_at', 'created_at'])->groupBy('order_id');
        $payments = $this->legacy->table('transactions as t')->join('payments as p', 'p.id', '=', 't.payment_sys_id')
            ->where('t.payable_type', 'like', '%Order')->orderBy('t.id')
            ->get(['t.payable_id', 'p.tag', 't.payment_trx_id', 't.status'])->keyBy('payable_id');
        $rows = [];

        $orders = $this->legacy->table('orders')->whereIn('status', ['delivered', 'canceled'])->orderBy('id')->cursor();
        foreach ($orders as $o) {
            if (! isset($stores[$o->shop_id])) {
                $this->exceptions['order_skipped'][] = ['order_id' => $o->id, 'reason' => 'store not imported'];

                continue;
            }
            $payment = $payments[$o->id] ?? null;
            $address = json_decode((string) $o->address, true) ?: [];
            $location = json_decode((string) $o->location, true) ?: [];
            $userId = isset($users[$o->user_id]) ? $o->user_id : null;

            $row = [
                'id' => $o->id,
                'user_id' => $userId,
                'is_guest' => 0,
                'order_amount' => round((float) $o->total_price, 3),
                'coupon_discount_amount' => 0,
                'store_discount_amount' => round((float) $o->total_discount, 3),
                'total_tax_amount' => round((float) $o->tax, 3),
                'delivery_charge' => round((float) $o->delivery_fee, 3),
                'original_delivery_charge' => round((float) $o->delivery_fee, 3),
                'dm_tips' => round((float) $o->tips, 3),
                'additional_charge' => round((float) $o->service_fee + (float) $o->small_order_fee, 3),
                'payment_status' => ((int) $o->payment_status === 2 || $o->status === 'delivered') ? 'paid' : 'unpaid',
                'payment_method' => match ($payment?->tag) {
                    'wallet' => 'wallet',
                    'cash' => 'cash_on_delivery',
                    default => 'thawani',
                },
                'transaction_reference' => $payment?->payment_trx_id ? Str::limit($payment->payment_trx_id, 30, '') : null,
                'order_status' => $o->status,
                'order_type' => $o->delivery_type === 'pickup' ? 'take_away' : 'delivery',
                'order_note' => $o->note,
                'store_id' => $o->shop_id,
                'zone_id' => $stores[$o->shop_id],
                'module_id' => $this->moduleId,
                'delivery_man_id' => isset($drivers[$o->deliveryman]) ? $o->deliveryman : null,
                'otp' => $o->otp ? (string) $o->otp : null,
                'delivery_address' => $o->delivery_type === 'pickup' ? null : json_encode([
                    'contact_person_name' => (string) $o->username,
                    'contact_person_number' => (string) $o->phone,
                    'contact_person_email' => $o->email,
                    'address_type' => 'others',
                    'address' => (string) ($address['address'] ?? ''),
                    'floor' => (string) ($address['floor'] ?? ''),
                    'road' => (string) ($address['office'] ?? ''),
                    'house' => (string) ($address['house'] ?? ''),
                    'longitude' => (string) ($location['longitude'] ?? ''),
                    'latitude' => (string) ($location['latitude'] ?? ''),
                ], JSON_UNESCAPED_UNICODE),
                'tax_status' => 'excluded',
                'checked' => 1,
                'scheduled' => 0,
                'edited' => 0,
                'pending' => $o->created_at,
                'created_at' => $o->created_at,
                'updated_at' => $o->updated_at,
            ];

            foreach ($histories[$o->id] ?? [] as $h) {
                if ($column = self::ORDER_STATUS_COLUMN[$h->status] ?? null) {
                    $row[$column] ??= $h->started_at ?? $h->created_at;
                }
            }
            $row[$o->status] ??= $o->updated_at;

            $rows[] = $row;
        }

        $this->insertChunked('orders', $this->uniformKeys($rows));
        $this->counts['orders'] = count($rows);
        $this->counts['orders_delivered'] = collect($rows)->where('order_status', 'delivered')->count();
        $this->counts['gmv_delivered'] = round(collect($rows)->where('order_status', 'delivered')->sum('order_amount'), 3);
    }

    /**
     * Lines are snapshotted from the imported item (the apps render order history from
     * `item_details`), with the option they were bought in and their add-on lines folded in.
     */
    private function importOrderDetails(): void
    {
        $orderIds = DB::table('orders')->pluck('id')->flip();
        $items = DB::table('items')->get()->keyBy('id');
        $categoryNames = DB::table('categories')->pluck('name', 'id');
        $addonNames = DB::table('add_ons')->pluck('name', 'id');
        $lines = $this->legacy->table('order_details')->whereIn('order_id', $orderIds->keys()->all())->orderBy('id')->get();
        $children = $lines->whereNotNull('parent_id')->groupBy('parent_id');
        // Add-on lines point at the add-on product's own stock, and Foodyman retires a stock row
        // whenever its price changes, so most sold stocks were never seen by importItems().
        $stockProduct = $this->legacy->table('stocks')->whereIn('id', $lines->pluck('stock_id')->unique()->all())->pluck('countable_id', 'id');
        $stockLabels = $this->legacy->table('stock_extras as se')->join('extra_values as ev', 'ev.id', '=', 'se.extra_value_id')
            ->whereIn('se.stock_id', $lines->pluck('stock_id')->unique()->all())
            ->get(['se.stock_id', 'ev.value'])->groupBy('stock_id')
            ->map(fn ($values) => $values->pluck('value')->map(fn ($v) => trim((string) $v))->all());
        $retired = $this->retiredProducts($stockProduct->values()->unique()->diff($items->keys())->all());
        $rows = [];

        foreach ($lines->whereNull('parent_id') as $d) {
            $productId = $stockProduct[$d->stock_id] ?? null;
            $item = $items[$productId] ?? $retired[$productId] ?? null;
            $labels = $stockLabels[$d->stock_id] ?? [];
            if (! $item) {
                $this->exceptions['order_line_without_item'][] = ['order_id' => $d->order_id, 'detail_id' => $d->id, 'stock_id' => $d->stock_id];
            }
            $quantity = max(1, (int) $d->quantity);

            $addons = [];
            $addonTotal = 0.0;
            foreach ($children[$d->id] ?? [] as $child) {
                $addonId = $stockProduct[$child->stock_id] ?? null;
                $addonQty = max(1, (int) $child->quantity);
                $unit = round((float) $child->origin_price / $addonQty, 3);
                $addons[] = ['id' => $addonId, 'name' => $addonNames[$addonId] ?? '', 'price' => $unit, 'quantity' => $addonQty, 'category_id' => null];
                $addonTotal += (float) $child->origin_price;
            }

            $rows[] = [
                'id' => $d->id,
                'order_id' => $d->order_id,
                'item_id' => isset($items[$productId]) ? $productId : null,
                'price' => round((float) $d->origin_price / $quantity, 3),
                'quantity' => $quantity,
                'tax_amount' => round((float) $d->tax, 3),
                'discount_on_item' => round((float) $d->discount, 3),
                'discount_type' => 'amount',
                'item_details' => $item ? $this->itemSnapshot($item, $categoryNames) : null,
                'variation' => json_encode($item ? $this->chosenVariation($item, $labels) : [], JSON_UNESCAPED_UNICODE),
                'add_ons' => json_encode($addons, JSON_UNESCAPED_UNICODE),
                'total_add_on_price' => round($addonTotal, 3),
                'variant' => null,
                'tax_status' => 'excluded',
                'created_at' => $d->created_at,
                'updated_at' => $d->updated_at,
            ];
        }

        $this->insertChunked('order_details', $rows);
        $this->counts['order_details'] = count($rows);
    }

    /**
     * Products deleted since they were sold get no item row, but their order lines still need a
     * snapshot to render: name, image and price as last known.
     *
     * @return array<int, object>
     */
    private function retiredProducts(array $productIds): array
    {
        $names = $this->translations('product_translations', 'product_id', ['title']);
        $out = [];

        foreach ($this->legacy->table('products')->whereIn('id', $productIds)->where('addon', 0)->get() as $p) {
            [$name] = $this->arabicFirst($names[$p->id] ?? [], 'title', "Item {$p->id}", null, null);
            $image = $this->legacyImageName($p->img);
            $out[$p->id] = (object) [
                'id' => (int) $p->id, 'name' => $name, 'description' => null, 'image' => $image,
                'images' => json_encode($image ? [['img' => $image, 'storage' => 's3']] : []),
                'category_id' => null, 'category_ids' => '[]', 'variations' => '[]', 'add_ons' => '[]',
                'attributes' => '[]', 'choice_options' => '[]', 'food_variations' => '[]',
                'price' => (float) $this->legacy->table('stocks')->where('countable_id', $p->id)->where('countable_type', 'like', '%Product')->min('price'),
                'tax' => 0, 'tax_type' => 'percent', 'discount' => 0, 'discount_type' => 'percent',
                'veg' => (int) $p->vegetarian, 'status' => 0, 'store_id' => (int) $p->shop_id,
                'module_id' => $this->moduleId, 'stock' => 0,
            ];
        }

        return $out;
    }

    private function itemSnapshot(object $item, $categoryNames): string
    {
        $snapshot = (array) $item;
        $snapshot['category_ids'] = collect(json_decode($item->category_ids, true) ?: [])
            ->map(fn ($c) => $c + ['name' => $categoryNames[$c['id']] ?? null])->all();
        foreach (['variations', 'add_ons', 'attributes', 'choice_options', 'food_variations'] as $key) {
            $snapshot[$key] = json_decode((string) $item->{$key}, true) ?: [];
        }
        $snapshot['price'] = (float) $item->price;

        return json_encode($snapshot, JSON_UNESCAPED_UNICODE);
    }

    /** The bought option, in the shape Helpers::get_varient() stores. */
    private function chosenVariation(object $item, array $labels): array
    {
        $chosen = [];
        foreach (json_decode((string) $item->food_variations, true) ?: [] as $group) {
            $picked = array_values(array_filter($group['values'], fn ($v) => in_array($v['label'], $labels, true)));
            if ($picked) {
                $chosen[] = array_merge($group, ['values' => $picked]);
            }
        }

        return $chosen;
    }

    // ---------------------------------------------------------------- money & reviews

    /**
     * Balances move as one opening credit each, so the ledger and users.wallet_balance agree.
     */
    private function importWallets(): void
    {
        $users = DB::table('users')->pluck('id')->flip();
        $total = 0.0;
        $count = 0;

        foreach ($this->legacy->table('wallets')->where('price', '>', 0)->whereNull('deleted_at')->get() as $w) {
            $balance = round((float) $w->price, 3);
            // Seller and driver accounts held a few customer-style balances; only customers have a wallet here.
            if (! isset($users[$w->user_id])) {
                $this->exceptions['wallet_not_on_a_customer'][] = [
                    'user_id' => $w->user_id,
                    'app_type' => $this->legacy->table('users')->where('id', $w->user_id)->value('app_type'),
                    'balance' => $balance,
                ];

                continue;
            }
            DB::table('users')->where('id', $w->user_id)->update(['wallet_balance' => $balance]);
            DB::table('wallet_transactions')->insert([
                'user_id' => $w->user_id,
                'transaction_id' => (string) Str::uuid(),
                'credit' => $balance, 'debit' => 0, 'admin_bonus' => 0, 'balance' => $balance,
                'transaction_type' => 'add_fund_by_admin',
                'reference' => 'Balance carried over from the previous Maksab app',
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            $total += $balance;
            $count++;
        }

        $this->counts['wallets'] = $count;
        $this->counts['wallet_total'] = round($total, 3);
    }

    /**
     * Legacy reviews rate an order, never an item. Customers rating the shop become the store's
     * rating histogram. The rest are drivers rating the customer, which this system has no place
     * for; they are only counted.
     */
    private function importReviews(): void
    {
        $histograms = [];
        $customerRatings = 0;

        foreach ($this->legacy->table('reviews')->whereNull('deleted_at')->where('reviewable_type', 'like', '%Order')->get() as $r) {
            if (! str_ends_with($r->assignable_type, 'Shop')) {
                $customerRatings++;

                continue;
            }
            $stars = max(1, min(5, (int) round((float) $r->rating)));
            $histograms[$r->assignable_id][$stars] = ($histograms[$r->assignable_id][$stars] ?? 0) + 1;
        }

        foreach ($histograms as $storeId => $stars) {
            $rating = [];
            foreach (range(1, 5) as $n) {
                $rating[$n] = $stars[$n] ?? 0;
            }
            DB::table('stores')->where('id', $storeId)->update(['rating' => json_encode($rating)]);
        }

        $this->counts['store_ratings'] = count($histograms);
        $this->counts['driver_ratings_of_customers_dropped'] = $customerRatings;
    }

    private function finalize(): void
    {
        DB::statement('UPDATE users u SET order_count = (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id AND o.order_status = "delivered")');
        DB::statement('UPDATE users u SET zone_id = (SELECT a.zone_id FROM customer_addresses a WHERE a.user_id = u.id ORDER BY a.id DESC LIMIT 1)');
        DB::statement('UPDATE stores s SET order_count = (SELECT COUNT(*) FROM orders o WHERE o.store_id = s.id AND o.order_status = "delivered"), total_order = (SELECT COUNT(*) FROM orders o WHERE o.store_id = s.id)');
        DB::statement('UPDATE items i SET order_count = (SELECT COALESCE(SUM(d.quantity), 0) FROM order_details d JOIN orders o ON o.id = d.order_id WHERE d.item_id = i.id AND o.order_status = "delivered")');
        DB::statement('UPDATE delivery_men m SET order_count = (SELECT COUNT(*) FROM orders o WHERE o.delivery_man_id = m.id AND o.order_status = "delivered")');

        // Profile photos live on Bunny too; without a storages row the image is looked up on local disk.
        foreach (['users' => 'App\Models\User', 'vendors' => 'App\Models\Vendor', 'delivery_men' => 'App\Models\DeliveryMan'] as $table => $type) {
            DB::statement(
                "INSERT INTO storages (data_type, data_id, `key`, value, created_at, updated_at)
                 SELECT ?, id, 'image', 's3', ?, ? FROM `{$table}` WHERE image IS NOT NULL",
                [$type, $this->now, $this->now]
            );
        }

        // Truncation reset the counter; new orders keep numbering from 100000 as before.
        $next = max(100000, (int) DB::table('orders')->max('id') + 1);
        DB::statement("ALTER TABLE `orders` AUTO_INCREMENT = {$next}");
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Oman numbers as +968XXXXXXXX. Anything that is not clearly one is reported and dropped.
     */
    private function phone(?string $raw, string $kind, int|string $id): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if ($digits === '') {
            return null;
        }
        $digits = preg_replace('/^(00)?968/', '', $digits);
        if (preg_match('/^[2-9]\d{7}$/', $digits)) {
            return '+968'.$digits;
        }
        $this->exceptions['unusable_phone'][] = ['kind' => $kind, 'id' => $id, 'phone' => $raw];

        return null;
    }

    /** The file name the image keeps in the new bucket (see the image copy step). */
    private function legacyImageName(?string $url): ?string
    {
        if (blank($url) || str_contains($url, 'googleusercontent.com')) {
            return null;
        }
        $name = basename(parse_url($url, PHP_URL_PATH) ?: $url);

        return str_contains($name, '.') ? $name : null;
    }

    /**
     * @param  array<string, array<string, string|null>>  $byLocale
     * @return array{0: string, 1: ?string} [Arabic base text, English translation]
     */
    private function arabicFirst(array $byLocale, string $field, string $fallback, ?string $kind, int|string|null $id): array
    {
        $ar = trim((string) ($byLocale['ar'][$field] ?? ''));
        $en = trim((string) ($byLocale['en'][$field] ?? ''));

        if ($kind && $ar === '') {
            $this->exceptions['missing_arabic'][] = ['kind' => $kind, 'id' => $id, 'english' => $en];
        } elseif ($kind && ! preg_match('/\p{Arabic}/u', $ar)) {
            $this->exceptions['arabic_without_arabic_letters'][] = ['kind' => $kind, 'id' => $id, 'text' => $ar];
        }

        return [$ar !== '' ? $ar : ($en !== '' ? $en : $fallback), $en !== '' ? $en : null];
    }

    /** @return array<int, array<string, array<string, string|null>>> owner id => locale => field => text */
    private function translations(string $table, string $foreignKey, array $fields): array
    {
        $out = [];
        foreach ($this->legacy->table($table)->whereNull('deleted_at')->orderBy('id')->get() as $row) {
            foreach ($fields as $field) {
                $out[$row->{$foreignKey}][$row->locale][$field] ??= $row->{$field};
            }
        }

        return $out;
    }

    private function translate(string $type, int|string $id, array $values): void
    {
        $rows = [];
        foreach ($values as $key => $value) {
            if (filled($value)) {
                $rows[] = ['translationable_type' => $type, 'translationable_id' => $id, 'locale' => 'en', 'key' => $key, 'value' => $value, 'created_at' => $this->now, 'updated_at' => $this->now];
            }
        }
        if ($rows) {
            DB::table('translations')->insert($rows);
        }
    }

    private function storages(string $type, int|string $id, array $images): void
    {
        $rows = [];
        foreach ($images as $key => $url) {
            if ($this->legacyImageName($url) ?? (str_contains((string) $url, '.') ? $url : null)) {
                $rows[] = ['data_type' => $type, 'data_id' => $id, 'key' => $key, 'value' => 's3', 'created_at' => $this->now, 'updated_at' => $this->now];
            }
        }
        if ($rows) {
            DB::table('storages')->insert($rows);
        }
    }

    private function slug(?string $text, string $kind, int|string $id): string
    {
        return Str::limit(Str::slug((string) $text), 200, '') ?: "{$kind}-{$id}";
    }

    private function clock(?string $value): string
    {
        $value = str_replace('-', ':', trim((string) $value));

        return preg_match('/^(\d{1,2}):(\d{2})$/', $value, $m) ? sprintf('%02d:%02d:00', min(23, (int) $m[1]), (int) $m[2]) : '00:00:00';
    }

    private function zoneForShop(object $shop, $assigned): ?int
    {
        foreach ($assigned as $row) {
            if (in_array((int) $row->zone_id, $this->zoneIds, true)) {
                return (int) $row->zone_id;
            }
        }

        return $shop->lat && $shop->lng ? $this->zoneAt((float) $shop->lat, (float) $shop->lng) : null;
    }

    /** The zone containing the point, otherwise the nearest one ($inside tells which). */
    private function zoneAt(float $lat, float $lng, ?bool &$inside = null): ?int
    {
        $point = sprintf('POINT(%F %F)', $lng, $lat);
        $zone = DB::table('zones')
            ->selectRaw('id, ST_Contains(coordinates, ST_GeomFromText(?)) AS inside', [$point])
            ->orderByRaw('ST_Contains(coordinates, ST_GeomFromText(?)) DESC, ST_Distance(coordinates, ST_GeomFromText(?))', [$point, $point])
            ->first();
        $inside = (bool) $zone?->inside;

        return $zone?->id;
    }

    /** Rows built with optional status timestamps must share one column list for a bulk insert. */
    private function uniformKeys(array $rows): array
    {
        $keys = array_fill_keys(array_unique(array_merge(...array_map('array_keys', $rows ?: [[]]))), null);

        return array_map(fn ($row) => array_merge($keys, $row), $rows);
    }

    private function insertChunked(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function report(): void
    {
        $this->newLine();
        $this->table(['What', 'Count'], collect($this->counts)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->table(['Exception', 'Rows'], collect($this->exceptions)->map(fn ($v, $k) => [$k, count($v)])->values()->all());

        $path = $this->option('report') ?: storage_path('app/legacy-import/report-'.now()->format('Ymd-His').'.json');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, json_encode(['counts' => $this->counts, 'exceptions' => $this->exceptions], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info("Report: {$path}");
    }
}
