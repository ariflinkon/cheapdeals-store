<?php

namespace App\Filament\Pages\Settings;

use App\Support\Settings;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Arr;

/** Turn optional modules on or off. Every product is a one-time purchase; there are no subscriptions. */
class FeatureSettings extends SettingsPage
{
    /** Switches shown here whose value lives in another settings group: field => settings key. */
    protected const ELSEWHERE = [
        'show_sales_count' => 'store.show_sales_count',
        'auto_cancel_pending' => 'checkout.auto_cancel_pending',
        'pending_expiry_minutes' => 'checkout.pending_expiry_minutes',
        'recent_hide_unpaid' => 'checkout.recent_hide_unpaid',
        'recent_unpaid_minutes' => 'checkout.recent_unpaid_minutes',
    ];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?string $slug = 'settings/features';

    protected static ?int $navigationSort = 6;

    public static function group(): string
    {
        return 'features';
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.settings.features');
    }

    public function getTitle(): string
    {
        return __('admin.settings.features');
    }

    protected function fields(): array
    {
        return [
            Section::make()->columns(2)->schema([
                Toggle::make('membership')->label(__('Membership'))
                    ->helperText(__('One-time-priced access pass to selected products. Off by default.')),
                Toggle::make('multi_currency')->label(__('Multi-currency display (USD for visitors outside Bangladesh)')),
                Toggle::make('affiliates')->label(__('Affiliate / referral program')),
                Toggle::make('gift_cards')->label(__('Gift cards & vouchers')),
                Toggle::make('wishlist')->label(__('Wishlist')),
                Toggle::make('reviews')->label(__('Reviews & ratings')),
                Toggle::make('product_qa')->label(__('Product Q&A')),
                Toggle::make('blog')->label(__('Blog')),
                Toggle::make('knowledge_base')->label(__('Help center / knowledge base')),
                Toggle::make('social_proof')->label(__('“Someone just bought” notifications')),
                Toggle::make('show_sales_count')->label(__('Show purchase counts'))
                    ->helperText(__('"Sold N times" on product cards, shop listings and product pages. A product can override this (Products → Media).')),
            ]),
            Section::make(__('Unpaid orders'))->columns(2)->schema([
                Toggle::make('auto_cancel_pending')->label(__('Cancel unpaid orders automatically'))->live()
                    ->helperText(__('The payment company is asked one last time before an order is cancelled.')),
                TextInput::make('pending_expiry_minutes')->label(__('Cancel after (minutes)'))->integer()->required()->minValue(15)->maxValue(43200)
                    ->visible(fn (Get $get) => (bool) $get('auto_cancel_pending')),
                Toggle::make('recent_hide_unpaid')->label(__('Hide unpaid orders from the recent orders list'))->live()
                    ->helperText(__('Pending orders leave the list on the product and checkout pages after this time. Cancelled orders never show.')),
                TextInput::make('recent_unpaid_minutes')->label(__('Hide after (minutes)'))->integer()->required()->minValue(1)->maxValue(1440)
                    ->visible(fn (Get $get) => (bool) $get('recent_hide_unpaid')),
            ]),
        ];
    }

    protected function mutateBeforeFill(array $values): array
    {
        return array_merge($values, array_map(fn (string $key) => setting($key, config('shebafile.defaults.'.$key, true)), self::ELSEWHERE));
    }

    protected function mutateBeforeSave(array $data): array
    {
        foreach (Arr::only(self::ELSEWHERE, array_keys($data)) as $field => $key) {
            app(Settings::class)->set($key, $data[$field]);
        }

        return Arr::except($data, array_keys(self::ELSEWHERE));
    }
}
