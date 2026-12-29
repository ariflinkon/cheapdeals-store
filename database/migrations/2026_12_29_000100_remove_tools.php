<?php

use App\Models\Menu;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Cheap Deals has no tools section (that belongs to ShebaFile): its tables and saved menu links go. */
return new class extends Migration
{
    public function up(): void
    {
        Menu::query()->get()->each(function (Menu $menu) {
            $items = $this->withoutTools($menu->items ?? []);
            if ($items !== ($menu->items ?? [])) {
                $menu->update(['items' => $items]);
            }
        });

        foreach (['tool_unlocks', 'tool_subscriptions', 'tool_plans', 'tools'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** @param  array<int, array<string, mixed>>  $items */
    protected function withoutTools(array $items): array
    {
        $kept = array_filter($items, fn (array $item) => ($item['target'] ?? null) !== 'tools.index' && ($item['display'] ?? null) !== 'tools'
            && ! preg_match('#^(https?://[^/]+)?/tools(/|$)#', (string) ($item['url'] ?? '')));

        return array_values(array_map(fn (array $item) => empty($item['children']) ? $item : [...$item, 'children' => $this->withoutTools($item['children'])], $kept));
    }
};
