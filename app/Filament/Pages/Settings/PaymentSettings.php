<?php

namespace App\Filament\Pages\Settings;

use App\Payments\Gateways\EpsGateway;
use App\Payments\Gateways\PayStationGateway;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Throwable;

/** PayStation and EPS credentials (sandbox / live) and which one customers pay with. Secrets are stored encrypted. */
class PaymentSettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $slug = 'settings/payments';

    protected static ?int $navigationSort = 7;

    public static function group(): string
    {
        return 'payments';
    }

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->can('payments.manage');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.settings.payments');
    }

    public function getTitle(): string
    {
        return __('admin.settings.payments');
    }

    protected function fields(): array
    {
        return [
            Section::make(__('Payment gateway'))->schema([
                Radio::make('gateway')->label(__('Customers pay with'))->inline()->required()
                    ->options(['paystation' => 'PayStation', 'eps' => 'EPS'])
                    ->helperText(__('If the chosen gateway is off or not set up, the other one is used.')),
            ]),
            Section::make('PayStation')->description(__('bKash, Nagad, Rocket, Upay and cards through PayStation (paystation.com.bd).'))
                ->columns(2)->schema([
                    Toggle::make('paystation_enabled')->label(__('Accept payments with PayStation'))->columnSpanFull(),
                    Radio::make('paystation_mode')->label(__('Mode'))->inline()->columnSpanFull()
                        ->options(['sandbox' => __('Sandbox (test payments)'), 'live' => __('Live (real money)')]),
                    TextInput::make('paystation_merchant_id')->label(__('Merchant ID')),
                    TextInput::make('paystation_password')->label(__('Password'))->password()->revealable()->helperText(static::secretHint('paystation_password')),
                    TextInput::make('paystation_title.bn')->label(__('Name at checkout').' (বাংলা)'),
                    TextInput::make('paystation_title.en')->label(__('Name at checkout').' (English)'),
                    Toggle::make('paystation_customer_pays_charge')->label(__('Customer pays the gateway fee'))
                        ->helperText(__('Off: the fee is taken from your money. On: it is added on top of the price.'))->columnSpanFull(),
                    Text::make(fn () => __('Send this notification (IPN) URL to PayStation so they can add it to your account: :url', ['url' => route('payment.ipn', 'paystation')]))
                        ->columnSpanFull(),
                ]),
            Section::make('EPS')->description(__('bKash, Nagad, Rocket, Upay, cards and internet banking through EPS (eps.com.bd).'))
                ->columns(2)->schema([
                    Toggle::make('eps_enabled')->label(__('Accept payments with EPS'))->columnSpanFull(),
                    Radio::make('eps_mode')->label(__('Mode'))->inline()->columnSpanFull()
                        ->options(['sandbox' => __('Sandbox (test payments)'), 'live' => __('Live (real money)')]),
                    TextInput::make('eps_merchant_id')->label(__('Merchant ID')),
                    TextInput::make('eps_store_id')->label(__('Store ID')),
                    TextInput::make('eps_username')->label(__('User name')),
                    TextInput::make('eps_password')->label(__('Password'))->password()->revealable()->helperText(static::secretHint('eps_password')),
                    TextInput::make('eps_hash_key')->label(__('Hash key'))->password()->revealable()->helperText(static::secretHint('eps_hash_key')),
                    TextInput::make('eps_title.bn')->label(__('Name at checkout').' (বাংলা)'),
                    TextInput::make('eps_title.en')->label(__('Name at checkout').' (English)'),
                    Text::make(fn () => __('Return URLs are sent with every payment; nothing to set up at EPS. Optional notification (IPN) URL: :url', ['url' => route('payment.ipn', 'eps')]))
                        ->columnSpanFull(),
                ]),
            Section::make(__('Development'))->visible(fn () => ! app()->isProduction())->schema([
                Toggle::make('test_gateway')->label(__('Test payment gateway (fake payments, never available on the live site)')),
            ]),
        ];
    }

    protected function formActions(): array
    {
        return [
            ...parent::formActions(),
            Action::make('testPayStation')->label(__('Test PayStation connection'))->color('gray')
                ->action(function () {
                    try {
                        app(PayStationGateway::class)->testConnection();
                        Notification::make()->title(__('PayStation connection works.'))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('PayStation connection failed'))->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Action::make('testEps')->label(__('Test EPS connection'))->color('gray')
                ->action(function () {
                    try {
                        app(EpsGateway::class)->testConnection();
                        Notification::make()->title(__('EPS connection works.'))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('EPS connection failed'))->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
        ];
    }
}
