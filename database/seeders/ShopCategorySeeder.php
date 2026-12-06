<?php

namespace Database\Seeders;

use App\Domain\Shops\ShopCategoryDefaults;
use Illuminate\Database\Seeder;

class ShopCategorySeeder extends Seeder
{
    public function run(): void
    {
        ShopCategoryDefaults::seed();
    }
}
