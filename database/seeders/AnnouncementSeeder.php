<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

use App\Models\Announcement;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $now = Carbon::now();
        $items = [];

        for ($i = 0; $i < 10; $i++) {
            $title = 'System update #' . ($i + 1);
            $content = "This is an example announcement item #" . ($i + 1) . ".\n"
                . "We are improving stability and performance across services.";

            $items[] = [
                'title'        => $title,
                'slug'         => Str::slug($title),
                'content'      => $content,
                'image'        => null,
                'is_active'    => true,
                'is_pinned'    => $i === 0,
                'show_popup'   => $i === 0,
                'published_at' => $now->copy()->subDays(max(0, 9 - $i)),
                'created_by'   => null,
                'updated_by'   => null,
                'created_at'   => $now,
                'updated_at'   => $now,
            ];
        }

        foreach (array_chunk($items, 50) as $chunk) {
            Announcement::query()->insert($chunk);
        }
    }
}
