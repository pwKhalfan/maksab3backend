<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OMR is priced in baisa (3 decimals), but every money column shipped with 2, so 1.250 was
 * stored as 1.25 and 0.125 as 0.13 even though the panel already displays 3 digits.
 *
 * Each column is rebuilt from its live definition (type, nullability, default, comment) rather
 * than with ->change(), which silently drops any modifier that isn't restated. Precision grows
 * by one so the integer range stays the same. Percentages, weights and rates are left alone.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'account_transactions' => ['amount', 'current_balance'],
        'additional_delivery_charges' => ['delay_reduce_charge', 'express_extra_charge'],
        'add_ons' => ['price'],
        'admin_wallets' => ['digital_received', 'manual_received', 'total_commission_earning'],
        'bogo_offer_items' => ['original_price', 'price'],
        'bogo_offer_store' => ['bundle_price'],
        'bundles' => ['base_price', 'discounted_price'],
        'bundle_items' => ['item_price', 'unit_price'],
        'coupons' => ['discount', 'max_discount', 'min_purchase'],
        'delivery_man_wallets' => ['collected_cash', 'pending_withdraw', 'total_earning', 'total_withdrawn'],
        'delivery_rules' => ['fixed_charge', 'maximum_delivery_charge', 'minimum_delivery_charge', 'per_km_charge'],
        'delivery_rule_charges' => ['charge'],
        'delivery_rule_dimension_charges' => ['charge'],
        'delivery_rule_weight_charges' => ['charge'],
        'discounts' => ['discount', 'max_discount', 'min_purchase'],
        'free_deliveries' => ['minimum_order_amount'],
        'happy_hours' => ['discount', 'min_order_amount'],
        'items' => ['discount', 'price'],
        'item_campaigns' => ['discount', 'price'],
        'module_zone' => [
            'fixed_shipping_charge', 'maximum_cod_order_amount', 'maximum_shipping_charge',
            'minimum_shipping_charge', 'per_km_shipping_charge',
        ],
        'orders' => [
            'adjusment', 'bogo_discount_amount', 'bundle_discount_amount', 'coupon_discount_amount',
            'delivery_charge', 'dm_tips', 'extra_discount_amount', 'order_amount',
            'original_delivery_charge', 'store_discount_amount', 'surge_amount', 'total_tax_amount',
        ],
        'order_details' => ['bogo_free_value', 'discount_on_item', 'price', 'tax_amount', 'total_add_on_price'],
        'order_payments' => ['amount'],
        'order_transactions' => [
            'admin_commission', 'delivery_charge', 'delivery_fee_comission', 'delivery_type_charge',
            'dm_tips', 'order_amount', 'original_delivery_charge', 'store_amount', 'surge_amount', 'tax',
        ],
        'parcel_categories' => ['charge', 'parcel_minimum_shipping_charge', 'parcel_per_km_shipping_charge'],
        'payment_requests' => ['payment_amount'],
        'provide_d_m_earnings' => ['amount'],
        'stores' => ['minimum_order', 'minimum_shipping_charge'],
        'store_configs' => ['minimum_booking'],
        'store_wallets' => ['collected_cash', 'pending_withdraw', 'total_earning', 'total_withdrawn'],
        'subscription_transactions' => ['paid_amount'],
        'surge_prices' => ['price'],
        'temp_products' => ['discount', 'price'],
        'wallet_payments' => ['amount'],
    ];

    public function up(): void
    {
        $this->rescale(fromScale: 2, toScale: 3);
    }

    public function down(): void
    {
        $this->rescale(fromScale: 3, toScale: 2);
    }

    private function rescale(int $fromScale, int $toScale): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($this->definitions($table, $columns) as $column) {
                if ((int) $column->NUMERIC_SCALE !== $fromScale) {
                    continue;
                }

                $precision = (int) $column->NUMERIC_PRECISION + ($toScale - $fromScale);

                DB::statement(sprintf(
                    'ALTER TABLE `%s` MODIFY `%s` %s(%d,%d)%s%s%s',
                    $table,
                    $column->COLUMN_NAME,
                    strtoupper($column->DATA_TYPE),
                    $precision,
                    $toScale,
                    $column->IS_NULLABLE === 'YES' ? ' NULL' : ' NOT NULL',
                    $this->defaultClause($column->COLUMN_DEFAULT),
                    $column->COLUMN_COMMENT !== '' ? ' COMMENT '.DB::getPdo()->quote($column->COLUMN_COMMENT) : '',
                ));
            }
        }
    }

    private function definitions(string $table, array $columns): array
    {
        $placeholders = implode(',', array_fill(0, count($columns), '?'));

        return DB::select(
            "SELECT COLUMN_NAME, DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ($placeholders)
               AND DATA_TYPE IN ('decimal', 'double')",
            [$table, ...$columns]
        );
    }

    // MySQL reports a missing default as NULL; MariaDB reports the string 'NULL' and may quote literals.
    private function defaultClause(?string $default): string
    {
        if ($default === null || strtoupper($default) === 'NULL') {
            return '';
        }

        $value = trim($default, "'");

        return is_numeric($value) ? ' DEFAULT '.$value : '';
    }
};
