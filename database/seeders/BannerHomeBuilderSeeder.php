<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BannerHomeBuilderSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $now = now();
        $slug = 'banner-home';

        DB::table('builders')->updateOrInsert(
            ['slug' => $slug],
            [
                'name' => 'Ảnh cưới banner trang chủ',
                'description' => 'Seeder mặc định cho banner trang chủ',
                'status' => 'published',
                'thumbnail' => null,
                'options' => null,
                'published_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $builderId = DB::table('builders')->where('slug', $slug)->value('id');
        if (! $builderId) {
            return;
        }

        $blocks = [
            [
                'title' => 'Ảnh cưới 1',
                'slug' => 'banner-home-1',
                'block_type' => 'carousel',
                'sort_order' => 0,
            ],
            [
                'title' => 'Ảnh cưới 2',
                'slug' => 'banner-home-2',
                'block_type' => 'carousel',
                'sort_order' => 1,
            ],
        ];

        foreach ($blocks as $block) {
            DB::table('builder_blocks')->updateOrInsert(
                ['builder_id' => $builderId, 'slug' => $block['slug']],
                [
                    'parent_id' => null,
                    'title' => $block['title'],
                    'block_type' => $block['block_type'],
                    'content' => null,
                    'media' => null,
                    'settings' => null,
                    'status' => 'published',
                    'target' => '_self',
                    'sort_order' => $block['sort_order'],
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }
    }
}
