<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three constraints the legacy (Foodyman) data cannot meet, each also wrong for live use:
 *
 *  - items.image / temp_products.image are varchar(30), sized for "YYYY-MM-DD-<uniqid>.webp".
 *    Legacy images are "<uuid>.jpg" (40 chars) and keep their names on Bunny.
 *  - stores.phone is unique, but one owner runs up to 15 branches on the same number.
 *  - vendors.phone is required, but 225 of 405 legacy owners never gave one. Vendors sign in with
 *    email + password, so the phone was never what identified them; it stays unique when present.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `items` MODIFY `image` VARCHAR(255) NULL');
        DB::statement('ALTER TABLE `temp_products` MODIFY `image` VARCHAR(255) NULL');
        DB::statement('ALTER TABLE `vendors` MODIFY `phone` VARCHAR(20) NULL');

        if ($this->indexExists('stores', 'restaurants_phone_unique')) {
            DB::statement('ALTER TABLE `stores` DROP INDEX `restaurants_phone_unique`');
        }
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `items` MODIFY `image` VARCHAR(30) NULL');
        DB::statement('ALTER TABLE `temp_products` MODIFY `image` VARCHAR(30) NULL');
        DB::statement('ALTER TABLE `vendors` MODIFY `phone` VARCHAR(20) NOT NULL');

        if (! $this->indexExists('stores', 'restaurants_phone_unique')) {
            DB::statement('ALTER TABLE `stores` ADD UNIQUE `restaurants_phone_unique` (`phone`)');
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->exists();
    }
};
