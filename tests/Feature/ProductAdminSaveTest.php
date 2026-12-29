<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Product;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProductAdminSaveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->artisan('cheapdeals:products')->assertSuccessful();
        $this->actingAs($this->makeUser('admin'), 'admin');
        Filament::setCurrentPanel('admin');
    }

    public function test_every_product_saves_and_keeps_its_old_file_and_ad_headlines(): void
    {
        foreach (Product::query()->get() as $product) {
            $product->files()->create(['name' => 'Old PDF', 'disk' => 'local', 'path' => 'x/a.pdf']);
            Livewire::test(EditProduct::class, ['record' => $product->id])->call('save')->assertHasNoErrors();
            $this->assertSame('x/a.pdf', $product->files()->sole()->path);
            $this->assertArrayHasKey('catalog', $product->fresh()->meta);
        }
        $this->assertArrayHasKey('hooks', Product::query()->where('slug', 'mobile-land-measurement-software-guide')->sole()->meta);
    }

    public function test_a_file_can_be_deleted_and_a_new_one_needs_its_link(): void
    {
        $product = Product::query()->where('slug', 'excel-shop-management-system')->sole();
        $product->files()->create(['name' => 'Old PDF', 'disk' => 'local', 'path' => 'x/a.pdf']);
        $product->files()->create(['name' => 'Drive', 'external_url' => 'https://drive.google.com/drive/folders/abcdefghijkl']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->set('data.files', collect($page->get('data.files'))->reject(fn (array $file) => $file['name'] === 'Old PDF')->all())
            ->call('save')->assertHasNoErrors();
        $this->assertSame(['Drive'], $product->files()->pluck('name')->all());

        $page->set('data.files.new', ['name' => 'No link', 'is_active' => true])->call('save')->assertHasErrors('data.files.new.external_url');
    }
}
