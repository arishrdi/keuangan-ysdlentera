<?php

use App\Enums\BillStatus;
use App\Enums\PaymentStatus;
use App\Models\AcademicYear;
use App\Models\ActivityLog;
use App\Models\Bill;
use App\Models\FeeRate;
use App\Models\Level;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('opens billing and payments pages for finance staff', function (string $state, string $route) {
    $this->actingAs(User::factory()->{$state}()->create())
        ->withSession([Level::SESSION_KEY => Level::ALL])
        ->get(route($route))
        ->assertOk();
})->with(['treasurer', 'principal', 'foundation'])->with(['billing.index', 'payments.index']);

it('forbids billing pages for admins and guardians', function (string $state) {
    $this->actingAs(User::factory()->{$state}()->create())
        ->get(route('billing.index'))
        ->assertForbidden();
})->with(['admin', 'guardian']);

it('lets only the treasurer open the issue page', function () {
    $this->actingAs(User::factory()->principal()->create())
        ->withSession([Level::SESSION_KEY => Level::ALL])
        ->get(route('billing.issue'))
        ->assertForbidden();
});

it('summarises billed, received and outstanding amounts per category', function () {
    $this->actingAs(User::factory()->principal()->create());
    $year = AcademicYear::factory()->active()->create();
    $spp = PaymentCategory::factory()->spp()->create();
    Bill::factory()->for($year)->for($spp)->create(['amount' => 300_000, 'paid_amount' => 300_000, 'status' => BillStatus::Paid]);
    Bill::factory()->for($year)->for($spp)->create(['amount' => 300_000, 'discount_amount' => 50_000]);
    Bill::factory()->for($year)->for($spp)->create(['amount' => 999_000, 'status' => BillStatus::Cancelled]);

    $summary = Livewire::test('pages::billing.index')->instance()->summary->get($spp->id);

    expect((int) $summary->total)->toBe(550_000)
        ->and((int) $summary->received)->toBe(300_000)
        ->and((int) $summary->outstanding_students)->toBe(1);
});

it('issues monthly bills for the selected months of the active level', function () {
    $level = Level::factory()->sd()->create();
    $year = AcademicYear::factory()->startingIn(2026)->active()->create();
    $spp = PaymentCategory::factory()->spp()->activeFor([$level])->create();
    FeeRate::factory()->for($level)->for($spp)->for($year)->create(['amount' => 200_000]);
    Student::factory()->count(3)->for($level)->create();
    Student::factory()->for(Level::factory()->smp())->create();
    $this->actingAs(User::factory()->treasurer()->create());
    session([Level::SESSION_KEY => $level->id]);

    Livewire::test('pages::billing.issue')
        ->set('categoryId', $spp->id)
        ->set('months', ['2026-07', '2026-08'])
        ->call('issue')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success', text: '6 tagihan diterbitkan.');

    expect(Bill::query()->count())->toBe(6);
});

it('refuses a category that is switched off for the level', function () {
    $level = Level::factory()->paud()->create();
    AcademicYear::factory()->active()->create();
    $dpp = PaymentCategory::factory()->dpp()->create();
    $this->actingAs(User::factory()->treasurer()->create());
    session([Level::SESSION_KEY => $level->id]);

    Livewire::test('pages::billing.issue')
        ->set('categoryId', $dpp->id)
        ->call('issue')
        ->assertHasErrors(['categoryId' => 'Pilih kategori yang aktif untuk jenjang ini.']);
});

it('records a cash payment at the counter from the student page', function () {
    Notification::fake();
    $level = Level::factory()->sd()->create();
    $student = Student::factory()->for($level)->create();
    $bill = Bill::factory()->forStudent($student)->for(PaymentCategory::factory()->dpp())->create(['amount' => 1_000_000]);
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->call('toggleBill', $bill->id)
        ->assertSet('allocations', [$bill->id => 1_000_000])
        ->set("allocations.{$bill->id}", 400_000)
        ->set('method', 'tunai')
        ->call('recordPayment')
        ->assertHasNoErrors()
        ->assertDispatched('open-receipt');

    expect($bill->refresh()->status)->toBe(BillStatus::Partial)
        ->and(Payment::query()->sole()->status)->toBe(PaymentStatus::Verified);
});

it('gives a discount from the student page', function () {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['amount' => 500_000]);
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->call('openDiscount', $bill->id)
        ->set('discountAmount', 500_000)
        ->set('discountReason', 'Yatim')
        ->call('applyDiscount')
        ->assertHasNoErrors();

    expect($bill->refresh()->status)->toBe(BillStatus::Paid);
});

it('edits an unpaid bill from the student page', function () {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['amount' => 150_000, 'due_date' => null]);
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->assertSee('Ubah')
        ->call('openEdit', $bill->id)
        ->assertSet('editAmount', 150_000)
        ->set('editDescription', 'Tunggakan 2025')
        ->set('editAmount', 90_000)
        ->set('editDueDate', '2026-12-01')
        ->call('updateBill')
        ->assertHasNoErrors();

    expect($bill->refresh()->amount)->toBe(90_000)
        ->and($bill->description)->toBe('Tunggakan 2025')
        ->and($bill->due_date->toDateString())->toBe('2026-12-01');
});

it('makes a bill free from the student page and can charge it again', function () {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['amount' => 150_000]);
    $this->actingAs(User::factory()->treasurer()->create());

    $page = Livewire::test('pages::billing.student', ['student' => $student])
        ->call('openEdit', $bill->id)
        ->set('editAmount', 0)
        ->call('updateBill')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success', text: 'Tagihan digratiskan dan berstatus lunas.');

    expect($bill->refresh()->amount)->toBe(0)
        ->and($bill->status)->toBe(BillStatus::Paid);

    $page->set('showSettled', true)
        ->assertSeeHtml('openEdit('.$bill->id.')')
        ->call('openEdit', $bill->id)
        ->set('editAmount', 150_000)
        ->call('updateBill')
        ->assertHasNoErrors();

    expect($bill->refresh()->status)->toBe(BillStatus::Unpaid);
});

it('deletes a free bill but not a paid one from the student page', function () {
    $student = Student::factory()->create();
    $free = Bill::factory()->forStudent($student)->create(['amount' => 0, 'status' => BillStatus::Paid]);
    $paid = Bill::factory()->forStudent($student)->create(['amount' => 150_000, 'paid_amount' => 150_000, 'status' => BillStatus::Paid]);
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->set('showSettled', true)
        ->assertSeeHtml('deleteBill('.$free->id.')')
        ->assertDontSeeHtml('deleteBill('.$paid->id.')')
        ->call('deleteBill', $free->id)
        ->call('deleteBill', $paid->id);

    $this->assertModelMissing($free);
    $this->assertModelExists($paid);
});

it('creates a single bill of zero as free but requires an amount', function () {
    $level = Level::factory()->sd()->create();
    AcademicYear::factory()->startingIn(2026)->active()->create();
    $spp = PaymentCategory::factory()->spp()->activeFor([$level])->create();
    $student = Student::factory()->for($level)->create();
    $this->actingAs(User::factory()->treasurer()->create());
    session([Level::SESSION_KEY => $level->id]);

    Livewire::test('pages::billing.issue')
        ->set('mode', 'perorangan')
        ->set('studentId', $student->id)
        ->set('categoryId', $spp->id)
        ->set('description', 'SPP Januari 2027')
        ->call('createSingle')
        ->assertHasErrors(['amount'])
        ->set('amount', 0)
        ->call('createSingle')
        ->assertHasNoErrors();

    $bill = $student->bills()->sole();

    expect($bill->amount)->toBe(0)
        ->and($bill->status)->toBe(BillStatus::Paid);
});

it('lets the principal view a student page but not record payments', function () {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['description' => 'SPP Juli 2026']);
    $this->actingAs(User::factory()->principal()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->assertSee('SPP Juli 2026')
        ->assertDontSee('Catat pembayaran')
        ->call('recordPayment')
        ->assertForbidden();
});

it('lets the treasurer verify and reject payments but not the principal', function () {
    Notification::fake();
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['amount' => 100_000]);
    $payment = Payment::factory()->for($student)->create(['amount' => 100_000, 'status' => PaymentStatus::Pending]);
    $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => 100_000]);

    $this->actingAs(User::factory()->principal()->create());
    Livewire::test('pages::payments.index')->call('show', $payment->id)->call('verify')->assertForbidden();

    $this->actingAs(User::factory()->treasurer()->create());
    Livewire::test('pages::payments.index')
        ->call('show', $payment->id)
        ->call('reject')
        ->assertHasErrors(['rejectionReason' => 'required'])
        ->call('verify')
        ->assertHasNoErrors();

    expect($payment->refresh()->status)->toBe(PaymentStatus::Verified);
});

it('ticks every unpaid bill of the current filter across all pages', function () {
    $this->actingAs(User::factory()->treasurer()->create());
    $year = AcademicYear::factory()->active()->create();
    $spp = PaymentCategory::factory()->spp()->create();
    $student = Student::factory()->create();
    $unpaid = Bill::factory()->count(35)->forStudent($student)->for($year)->for($spp)->create();
    Bill::factory()->forStudent($student)->for($year)->for($spp)->create(['paid_amount' => 10_000, 'status' => BillStatus::Partial]);
    Bill::factory()->forStudent($student)->for($year)->for($spp)->create(['status' => BillStatus::Cancelled]);
    $pending = Bill::factory()->forStudent($student)->for($year)->for($spp)->create();
    Payment::factory()->for($student)->create(['status' => PaymentStatus::Pending])
        ->allocations()->create(['bill_id' => $pending->id, 'amount' => 10_000]);
    Bill::factory()->forStudent($student)->for($year)->for(PaymentCategory::factory()->dpp())->create();

    Livewire::test('pages::billing.index')
        ->set('categoryId', $spp->id)
        ->call('selectAllBills')
        ->assertSet('selectedBillIds', $unpaid->map(fn (Bill $bill) => (string) $bill->id)->all())
        ->call('nextPage')
        ->assertCount('selectedBillIds', 35)
        ->set('categoryId', null)
        ->assertSet('selectedBillIds', []);
});

it('cancels the ticked bills and skips those paid in the meantime', function () {
    $this->actingAs(User::factory()->treasurer()->create());
    $year = AcademicYear::factory()->active()->create();
    [$first, $second, $paid, $unticked] = Bill::factory()->count(4)->for($year)->create();

    $page = Livewire::test('pages::billing.index')
        ->set('selectedBillIds', [(string) $first->id, (string) $second->id, (string) $paid->id])
        ->call('openCancellation')
        ->assertDispatched('open-modal', name: 'bills-cancel')
        ->call('cancelSelectedBills')
        ->assertHasErrors(['cancellationReason' => 'required']);

    Payment::factory()->for($paid->student)->create(['status' => PaymentStatus::Pending])
        ->allocations()->create(['bill_id' => $paid->id, 'amount' => 10_000]);

    $page->set('cancellationReason', 'Salah terbit')
        ->call('cancelSelectedBills')
        ->assertHasNoErrors()
        ->assertSet('selectedBillIds', [])
        ->assertDispatched('toast', variant: 'warning', text: '2 tagihan dibatalkan. 1 dilewati karena sudah ada pembayaran atau sudah dibatalkan.');

    expect($first->refresh()->status)->toBe(BillStatus::Cancelled)
        ->and($first->cancellation_reason)->toBe('Salah terbit')
        ->and($first->cancelled_at)->not->toBeNull()
        ->and($second->refresh()->status)->toBe(BillStatus::Cancelled)
        ->and($paid->refresh()->status)->toBe(BillStatus::Unpaid)
        ->and($unticked->refresh()->status)->toBe(BillStatus::Unpaid)
        ->and(ActivityLog::query()->where('action', 'bill.bulk_cancelled')->sole()->properties)
        ->toMatchArray(['reason' => 'Salah terbit', 'bill_ids' => [$first->id, $second->id]]);
});

it('never cancels bills of a level the treasurer is not assigned to', function () {
    $year = AcademicYear::factory()->active()->create();
    $bill = Bill::factory()->forStudent(Student::factory()->for(Level::factory()->smp())->create())->for($year)->create();
    $this->actingAs(User::factory()->treasurer()->create(['level_id' => Level::factory()->sd()->create()->id]));

    Livewire::test('pages::billing.index')
        ->set('selectedBillIds', [(string) $bill->id])
        ->set('cancellationReason', 'Salah terbit')
        ->call('cancelSelectedBills');

    expect($bill->refresh()->status)->toBe(BillStatus::Unpaid);
});

it('forbids bulk cancellation and deletion for staff who cannot manage billing', function (string $method) {
    $this->actingAs(User::factory()->principal()->create());
    AcademicYear::factory()->active()->create();

    Livewire::test('pages::billing.index')
        ->assertDontSee('Centang semua')
        ->call($method)
        ->assertForbidden();
})->with(['selectAllBills', 'openCancellation', 'cancelSelectedBills', 'openDeletion', 'deleteSelectedBills']);

it('permanently deletes the ticked bills and keeps those with any payment history', function () {
    $this->actingAs(User::factory()->treasurer()->create());
    $year = AcademicYear::factory()->active()->create();
    [$unpaid, $rejected, $unticked] = Bill::factory()->count(3)->for($year)->create(['description' => 'SPP Juli', 'amount' => 150_000]);
    $partial = Bill::factory()->for($year)->create(['paid_amount' => 10_000, 'status' => BillStatus::Partial]);
    Payment::factory()->for($rejected->student)->create(['status' => PaymentStatus::Rejected])
        ->allocations()->create(['bill_id' => $rejected->id, 'amount' => 10_000]);

    Livewire::test('pages::billing.index')
        ->set('selectedBillIds', [(string) $unpaid->id, (string) $rejected->id, (string) $partial->id])
        ->call('openDeletion')
        ->assertDispatched('open-modal', name: 'bills-delete')
        ->call('deleteSelectedBills')
        ->assertHasNoErrors()
        ->assertSet('selectedBillIds', [])
        ->assertDispatched('toast', variant: 'warning', text: '1 tagihan dihapus permanen. 2 dilewati karena memiliki riwayat pembayaran.');

    expect(Bill::query()->orderBy('id')->pluck('id')->all())->toBe([$rejected->id, $unticked->id, $partial->id])
        ->and(ActivityLog::query()->where('action', 'bill.deleted')->sole()->properties['bills'])
        ->toBe([['id' => $unpaid->id, 'student' => $unpaid->student->name, 'description' => 'SPP Juli', 'amount' => 150_000, 'status' => 'belum_bayar']]);
});

it('ticks and deletes cancelled bills when only cancelled bills are listed', function () {
    $this->actingAs(User::factory()->treasurer()->create());
    $year = AcademicYear::factory()->active()->create();
    $cancelled = Bill::factory()->for($year)->create(['status' => BillStatus::Cancelled]);
    $unpaid = Bill::factory()->for($year)->create();

    Livewire::test('pages::billing.index')
        ->set('status', BillStatus::Cancelled->value)
        ->call('selectAllBills')
        ->assertSet('selectedBillIds', [(string) $cancelled->id])
        ->call('deleteSelectedBills');

    expect(Bill::query()->pluck('id')->all())->toBe([$unpaid->id]);
});

it('never deletes bills of a level the treasurer is not assigned to', function () {
    $year = AcademicYear::factory()->active()->create();
    $bill = Bill::factory()->forStudent(Student::factory()->for(Level::factory()->smp())->create())->for($year)->create();
    $this->actingAs(User::factory()->treasurer()->create(['level_id' => Level::factory()->sd()->create()->id]));

    Livewire::test('pages::billing.index')
        ->set('selectedBillIds', [(string) $bill->id])
        ->call('deleteSelectedBills');

    $this->assertModelExists($bill);
});

it('permanently deletes a never paid bill from the student page', function (BillStatus $status) {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create(['status' => $status]);
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->set('showSettled', true)
        ->assertSeeHtml('deleteBill('.$bill->id.')')
        ->call('deleteBill', $bill->id)
        ->assertDispatched('toast', variant: 'success', text: 'Tagihan dihapus permanen.');

    $this->assertModelMissing($bill);
})->with([BillStatus::Unpaid, BillStatus::Cancelled]);

it('refuses to delete a bill with payment history or of another student from the student page', function () {
    $student = Student::factory()->create();
    $rejected = Bill::factory()->forStudent($student)->create();
    Payment::factory()->for($student)->create(['status' => PaymentStatus::Rejected])
        ->allocations()->create(['bill_id' => $rejected->id, 'amount' => 10_000]);
    $foreign = Bill::factory()->create();
    $this->actingAs(User::factory()->treasurer()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->assertDontSeeHtml('deleteBill('.$rejected->id.')')
        ->call('deleteBill', $rejected->id)
        ->assertDispatched('toast', variant: 'warning', text: 'Tagihan yang memiliki riwayat pembayaran tidak bisa dihapus.')
        ->call('deleteBill', $foreign->id);

    $this->assertModelExists($rejected);
    $this->assertModelExists($foreign);
});

it('forbids deleting a bill from the student page for staff who cannot manage billing', function () {
    $student = Student::factory()->create();
    $bill = Bill::factory()->forStudent($student)->create();
    $this->actingAs(User::factory()->principal()->create());

    Livewire::test('pages::billing.student', ['student' => $student])
        ->call('deleteBill', $bill->id)
        ->assertForbidden();

    $this->assertModelExists($bill);
});
