<?php

use App\Enums\BillingCycle;
use App\Enums\PaymentChannelType;
use App\Models\AcademicYear;
use App\Models\Bill;
use App\Models\CashAccount;
use App\Models\FeeRate;
use App\Models\Level;
use App\Models\PaymentCategory;
use App\Models\PaymentChannel;
use App\Models\UniformItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('opens payment settings pages only for admins', function (string $route) {
    $this->actingAs(User::factory()->admin()->create())->get(route($route))->assertOk();
    $this->actingAs(User::factory()->treasurer()->create())->withSession([Level::SESSION_KEY => Level::ALL])->get(route($route))->assertForbidden();
})->with(['admin.fee-rates', 'admin.uniform-items', 'admin.payment-channels']);

it('switches a category off for one level only', function () {
    $this->actingAs(User::factory()->admin()->create());
    $paud = Level::factory()->paud()->create();
    $sd = Level::factory()->sd()->create();
    $dpp = PaymentCategory::factory()->dpp()->activeFor([$paud, $sd])->create();

    Livewire::test('pages::admin.fee-rates')->call('toggleActive', $dpp->id, $paud->id);

    expect($dpp->isActiveFor($paud))->toBeFalse()
        ->and($dpp->isActiveFor($sd))->toBeTrue();
});

it('toggles whether a category may be paid in installments', function () {
    $this->actingAs(User::factory()->admin()->create());
    $spp = PaymentCategory::factory()->spp()->create();

    Livewire::test('pages::admin.fee-rates')->call('toggleInstallable', $spp->id);

    expect($spp->refresh()->is_installable)->toBeTrue();
});

it('adds a payment category that is active for every level', function () {
    $this->actingAs(User::factory()->admin()->create());
    [$paud, $sd] = [Level::factory()->paud()->create(), Level::factory()->sd()->create()];

    Livewire::test('pages::admin.fee-rates')
        ->call('createCategory')
        ->set('category_name', 'Kegiatan Tahunan')
        ->set('category_billing_cycle', BillingCycle::OneTime->value)
        ->set('category_is_installable', true)
        ->call('saveCategory')
        ->assertHasNoErrors();

    $category = PaymentCategory::query()->sole();

    expect($category)
        ->code->toBe('KEGIATAN_TAHUNAN')
        ->billing_cycle->toBe(BillingCycle::OneTime)
        ->is_installable->toBeTrue()
        ->and($category->isActiveFor($paud))->toBeTrue()
        ->and($category->isActiveFor($sd))->toBeTrue();
});

it('rejects a duplicate category name and a per-item cycle for a new category', function () {
    $this->actingAs(User::factory()->admin()->create());
    PaymentCategory::factory()->dpp()->create();

    Livewire::test('pages::admin.fee-rates')
        ->call('createCategory')
        ->set('category_name', 'DPP')
        ->set('category_billing_cycle', BillingCycle::Itemized->value)
        ->call('saveCategory')
        ->assertHasErrors(['category_name', 'category_billing_cycle']);
});

it('renames a category but keeps the billing cycle once it has bills', function () {
    $this->actingAs(User::factory()->admin()->create());
    $spp = PaymentCategory::factory()->spp()->create();
    Bill::factory()->create(['payment_category_id' => $spp->id]);

    Livewire::test('pages::admin.fee-rates')
        ->call('editCategory', $spp->id)
        ->set('category_name', 'SPP Bulanan')
        ->set('category_billing_cycle', BillingCycle::OneTime->value)
        ->call('saveCategory')
        ->assertHasNoErrors();

    expect($spp->refresh())
        ->name->toBe('SPP Bulanan')
        ->billing_cycle->toBe(BillingCycle::Monthly);
});

it('deletes an unused category with its rates but keeps one that has bills', function () {
    $this->actingAs(User::factory()->admin()->create());
    $unused = PaymentCategory::factory()->create();
    FeeRate::factory()->create(['payment_category_id' => $unused->id]);
    $billed = PaymentCategory::factory()->create();
    Bill::factory()->create(['payment_category_id' => $billed->id]);

    Livewire::test('pages::admin.fee-rates')
        ->call('deleteCategory', $unused->id)
        ->call('deleteCategory', $billed->id);

    expect(PaymentCategory::query()->pluck('id')->all())->toBe([$billed->id])
        ->and(FeeRate::query()->count())->toBe(0);
});

it('saves a rate for the active academic year and rejects a duplicate', function () {
    $this->actingAs(User::factory()->admin()->create());
    $year = AcademicYear::factory()->active()->create();
    $level = Level::factory()->sd()->create();
    $spp = PaymentCategory::factory()->spp()->create();

    $save = fn () => Livewire::test('pages::admin.fee-rates')
        ->set('level_id', $level->id)
        ->set('payment_category_id', $spp->id)
        ->set('amount', 250_000)
        ->call('save');

    $save()->assertHasNoErrors();
    $save()->assertHasErrors(['grade' => 'Tarif untuk kategori, jenjang, dan tingkat ini sudah ada.']);

    expect(FeeRate::query()->sole())
        ->academic_year_id->toBe($year->id)
        ->grade->toBeNull()
        ->amount->toBe(250_000);
});

it('does not accept a rate for the uniform category', function () {
    $this->actingAs(User::factory()->admin()->create());
    AcademicYear::factory()->active()->create();

    Livewire::test('pages::admin.fee-rates')
        ->set('level_id', Level::factory()->sd()->create()->id)
        ->set('payment_category_id', PaymentCategory::factory()->uniform()->create()->id)
        ->set('amount', 100_000)
        ->call('save')
        ->assertHasErrors(['payment_category_id' => 'Tarif seragam diatur di katalog seragam.']);
});

it('adds a uniform item to the catalog', function () {
    $this->actingAs(User::factory()->admin()->create());
    $level = Level::factory()->sd()->create();

    Livewire::test('pages::admin.uniform-items')
        ->set('level_id', $level->id)
        ->set('name', 'Seragam batik')
        ->set('size', 'M')
        ->set('price', 120_000)
        ->call('save')
        ->assertHasNoErrors();

    expect(UniformItem::query()->sole()->label())->toBe('Seragam batik (M)');
});

it('stores a QRIS image privately', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->admin()->create());

    $level = Level::factory()->sd()->create();
    $bankAccount = CashAccount::factory()->bank()->for($level)->create();

    Livewire::test('pages::admin.payment-channels')
        ->set('level_id', $level->id)
        ->set('cash_account_id', $bankAccount->id)
        ->set('type', PaymentChannelType::Qris->value)
        ->set('name', 'QRIS SD')
        ->set('qrisImage', UploadedFile::fake()->image('qris.png'))
        ->call('save')
        ->assertHasNoErrors();

    $channel = PaymentChannel::query()->sole();

    Storage::disk('local')->assertExists($channel->qris_image_path);
    expect($channel->cash_account_id)->toBe($bankAccount->id);
});

it('only links a channel to a bank account of the same level', function () {
    $this->actingAs(User::factory()->admin()->create());
    $sd = Level::factory()->sd()->create();
    $smpBank = CashAccount::factory()->bank()->for(Level::factory()->smp())->create();

    Livewire::test('pages::admin.payment-channels')
        ->set('level_id', $sd->id)
        ->set('cash_account_id', $smpBank->id)
        ->set('name', 'BSI SD')
        ->set('bank_name', 'BSI')
        ->set('account_number', '123')
        ->set('account_holder', 'Yayasan')
        ->call('save')
        ->assertHasErrors(['cash_account_id' => 'exists']);
});

it('requires bank details for a bank account', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test('pages::admin.payment-channels')
        ->set('level_id', Level::factory()->sd()->create()->id)
        ->set('name', 'BSI SD')
        ->call('save')
        ->assertHasErrors(['bank_name' => 'required', 'account_number' => 'required', 'account_holder' => 'required']);
});
