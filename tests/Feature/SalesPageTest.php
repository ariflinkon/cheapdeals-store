<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\SalesPitch;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesPageTest extends TestCase
{
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->artisan('cheapdeals:products')->assertSuccessful();
        $this->product = Product::query()->where('slug', 'excel-shop-management-system')->firstOrFail();
    }

    public function test_the_page_sells_with_a_headline_and_has_no_shop_chrome(): void
    {
        $this->get($this->product->url())->assertOk()
            ->assertSee('<h1>দোকানের পুরো হিসাব এক Excel ফাইলে</h1>', false)
            ->assertSee('href="#order"', false)
            ->assertDontSee('aria-label="breadcrumb"', false)
            ->assertDontSee(route('cart.add', $this->product->id), false)
            ->assertDontSee(route('wishlist.toggle', $this->product->id), false)
            ->assertDontSee('name="note"', false);
    }

    public function test_a_wrong_phone_number_returns_to_the_form_with_the_message_at_the_field(): void
    {
        $url = $this->product->url();
        $wrong = ['name' => 'Rahim', 'email' => 'rahim@example.com', 'phone' => '0171', 'checkout_token' => str_repeat('a', 40)];

        $this->from($url)->post(route('checkout.express', $this->product), $wrong)
            ->assertRedirect($url.'#order')->assertSessionHasErrors(['phone' => __('checkout.phone_invalid')]);
        $this->from($url)->followingRedirects()->post(route('checkout.express', $this->product), $wrong)->assertOk()
            ->assertSee('aria-invalid="true"', false)->assertSee(__('checkout.phone_invalid'))->assertSee('value="Rahim"', false);
    }

    public function test_the_courses_menu_page_lists_courses(): void
    {
        $this->get('/shop?type=course')->assertOk()->assertSee(t(Product::query()->where('slug', 'visa-processing-course-bangla')->value('name'), 'bn'));
    }

    public function test_a_short_description_in_another_shape_is_kept_whole(): void
    {
        $this->assertSame(['একবার', 'দুইবার'], SalesPitch::parse('<p><strong>শিরোনাম</strong></p><p>কথা</p><ul><li>একবার</li><li>দুইবার</li></ul>')['points']);

        $free = SalesPitch::parse('<p>শুধু একটি অনুচ্ছেদ</p><p>আরেকটি</p>');
        $this->assertSame('', $free['headline']);
        $this->assertStringContainsString('আরেকটি', $free['rest']);
    }
}
