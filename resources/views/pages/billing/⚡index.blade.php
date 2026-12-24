<?php

use App\Actions\Billing\CancelBills;
use App\Actions\Billing\DeleteBills;
use App\Enums\BillStatus;
use App\Models\AcademicYear;
use App\Models\Bill;
use App\Models\Classroom;
use App\Models\Level;
use App\Models\PaymentCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Tagihan')] class extends Component {
    use WithPagination;

    #[Url(as: 'cari')]
    public string $search = '';

    #[Url(as: 'kategori')]
    public ?int $categoryId = null;

    #[Url]
    public string $status = '';

    #[Url(as: 'kelas')]
    public ?int $classroomId = null;

    #[Url(as: 'tahun')]
    public ?int $academicYearId = null;

    /**
     * Ids of the bills ticked for cancellation or deletion, kept while moving between pages.
     *
     * @var array<int, string>
     */
    public array $selectedBillIds = [];

    public string $cancellationReason = '';

    public function mount(): void
    {
        $this->academicYearId ??= AcademicYear::current()?->id;
    }

    /**
     * Changing a filter drops the selection, so bills that are no longer listed are never cancelled or deleted unseen.
     */
    public function updated(string $property): void
    {
        if (str_starts_with($property, 'selectedBillIds') || $property === 'cancellationReason') {
            return;
        }

        $this->reset('selectedBillIds');
        $this->resetPage();
    }

    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('manage-billing');
    }

    #[Computed]
    public function activeLevel(): ?Level
    {
        return Level::active();
    }

    /**
     * @return Collection<int, PaymentCategory>
     */
    #[Computed]
    public function categories(): Collection
    {
        return PaymentCategory::query()->ordered()->get();
    }

    /**
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()->orderByDesc('starts_on')->get();
    }

    /**
     * @return Collection<int, Classroom>
     */
    #[Computed]
    public function classrooms(): Collection
    {
        return Classroom::query()
            ->with('level')
            ->where('academic_year_id', $this->academicYearId)
            ->when($this->activeLevel, fn ($query, Level $level) => $query->whereBelongsTo($level))
            ->orderBy('grade')
            ->orderBy('name')
            ->get();
    }

    /**
     * Bills of the active level and academic year, excluding cancelled ones unless asked for.
     *
     * @return Builder<Bill>
     */
    private function scopedBills(): Builder
    {
        return Bill::query()
            ->where('academic_year_id', $this->academicYearId)
            ->when($this->activeLevel, fn ($query, Level $level) => $query->whereBelongsTo($level));
    }

    /**
     * Totals per category for the monitoring cards.
     *
     * @return SupportCollection<int, object{payment_category_id: int, total: int, received: int, students: int, outstanding_students: int}>
     */
    #[Computed]
    public function summary(): SupportCollection
    {
        return $this->scopedBills()
            ->where('status', '!=', BillStatus::Cancelled)
            ->groupBy('payment_category_id')
            ->select('payment_category_id')
            ->selectRaw('sum(amount - discount_amount) as total')
            ->selectRaw('sum(paid_amount) as received')
            ->selectRaw('count(distinct student_id) as students')
            ->selectRaw('count(distinct case when status in (?, ?) then student_id end) as outstanding_students', [BillStatus::Unpaid->value, BillStatus::Partial->value])
            ->toBase()
            ->get()
            ->keyBy('payment_category_id');
    }

    /**
     * Scoped bills narrowed down by the filters above the table.
     *
     * @return Builder<Bill>
     */
    private function filteredBills(): Builder
    {
        return $this->scopedBills()
            ->when($this->categoryId, fn ($query, int $categoryId) => $query->where('payment_category_id', $categoryId))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->classroomId, fn ($query, int $classroomId) => $query->whereHas(
                'student.enrollments',
                fn ($query) => $query->where('classroom_id', $classroomId),
            ))
            ->when($this->search !== '', fn ($query) => $query->whereHas('student', fn ($query) => $query
                ->where('name', 'like', '%'.$this->search.'%')
                ->orWhere('nis', 'like', '%'.$this->search.'%')));
    }

    /**
     * @return LengthAwarePaginator<int, Bill>
     */
    #[Computed]
    public function bills(): LengthAwarePaginator
    {
        return $this->filteredBills()
            ->with(['student.currentEnrollment.classroom', 'paymentCategory', 'level'])
            ->withPendingAmount()
            ->withExists('allocations')
            ->orderByRaw('due_date is null')
            ->orderBy('due_date')
            ->orderBy('id')
            ->paginate(30);
    }

    /**
     * Whether only cancelled bills are listed; those can still be deleted, but not cancelled again.
     */
    #[Computed]
    public function showsCancelledOnly(): bool
    {
        return $this->status === BillStatus::Cancelled->value;
    }

    /**
     * Bills of the current filter that can be ticked, on all pages.
     *
     * @return Builder<Bill>
     */
    private function selectableBills(): Builder
    {
        return $this->showsCancelledOnly
            ? $this->filteredBills()->neverPaid()
            : $this->filteredBills()->withoutPayments();
    }

    #[Computed]
    public function selectableCount(): int
    {
        return $this->canManage ? $this->selectableBills()->count() : 0;
    }

    /**
     * Tick every selectable bill of the current filter, on all pages.
     */
    public function selectAllBills(): void
    {
        $this->authorize('manage-billing');

        $this->selectedBillIds = $this->selectableBills()
            ->pluck('id')
            ->map(fn (int $id): string => (string) $id)
            ->all();
    }

    public function openCancellation(): void
    {
        $this->authorize('manage-billing');

        if ($this->selectedBillIds === []) {
            $this->dispatch('toast', variant: 'warning', text: 'Centang tagihan yang akan dibatalkan terlebih dahulu.');

            return;
        }

        $this->resetErrorBag();
        $this->cancellationReason = '';

        $this->dispatch('open-modal', name: 'bills-cancel');
    }

    public function cancelSelectedBills(CancelBills $cancelBills): void
    {
        $this->authorize('manage-billing');

        $this->validate([
            'selectedBillIds' => ['required', 'array'],
            'selectedBillIds.*' => ['integer'],
            'cancellationReason' => ['required', 'string', 'max:255'],
        ], [], ['selectedBillIds' => 'tagihan', 'cancellationReason' => 'alasan pembatalan']);

        $selectedCount = count($this->selectedBillIds);
        $billIds = $this->scopedBills()->whereKey($this->selectedBillIds)->pluck('id')->all();
        $cancelledCount = $cancelBills->handle($billIds, $this->cancellationReason);
        $skippedCount = $selectedCount - $cancelledCount;

        $this->reset('selectedBillIds', 'cancellationReason');
        $this->resetPage();
        unset($this->bills, $this->summary, $this->selectableCount);

        $this->dispatch('close-modal', name: 'bills-cancel');
        $this->dispatch(
            'toast',
            variant: $skippedCount > 0 ? 'warning' : 'success',
            text: $cancelledCount.' tagihan dibatalkan.'.($skippedCount > 0 ? ' '.$skippedCount.' dilewati karena sudah ada pembayaran atau sudah dibatalkan.' : ''),
        );
    }

    public function openDeletion(): void
    {
        $this->authorize('manage-billing');

        if ($this->selectedBillIds === []) {
            $this->dispatch('toast', variant: 'warning', text: 'Centang tagihan yang akan dihapus terlebih dahulu.');

            return;
        }

        $this->dispatch('open-modal', name: 'bills-delete');
    }

    public function deleteSelectedBills(DeleteBills $deleteBills): void
    {
        $this->authorize('manage-billing');

        $this->validate([
            'selectedBillIds' => ['required', 'array'],
            'selectedBillIds.*' => ['integer'],
        ], [], ['selectedBillIds' => 'tagihan']);

        $selectedCount = count($this->selectedBillIds);
        $billIds = $this->scopedBills()->whereKey($this->selectedBillIds)->pluck('id')->all();
        $deletedCount = $deleteBills->handle($billIds);
        $skippedCount = $selectedCount - $deletedCount;

        $this->reset('selectedBillIds');
        $this->resetPage();
        unset($this->bills, $this->summary, $this->selectableCount);

        $this->dispatch('close-modal', name: 'bills-delete');
        $this->dispatch(
            'toast',
            variant: $skippedCount > 0 ? 'warning' : 'success',
            text: $deletedCount.' tagihan dihapus permanen.'.($skippedCount > 0 ? ' '.$skippedCount.' dilewati karena memiliki riwayat pembayaran.' : ''),
        );
    }
}; ?>

<div>
    <x-page-header
        title="Tagihan"
        :meta="[($this->activeLevel ? 'Jenjang '.$this->activeLevel->name : 'Semua jenjang')]"
        description="Pantau tagihan dan pembayaran lima kategori."
    >
        <x-slot:actions>
            <select class="select select-sm w-40" wire:model.live="academicYearId" aria-label="Tahun ajaran">
                @foreach ($this->academicYears as $academicYear)
                    <option value="{{ $academicYear->id }}" wire:key="year-{{ $academicYear->id }}">{{ $academicYear->name }}</option>
                @endforeach
            </select>
            @if ($this->canManage)
                <a href="{{ route('billing.issue') }}" class="btn btn-primary" wire:navigate>
                    <x-icon name="plus" class="size-4" /> Terbitkan tagihan
                </a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        @foreach ($this->categories as $category)
            @php
                $row = $this->summary->get($category->id);
                $total = (int) ($row->total ?? 0);
                $received = (int) ($row->received ?? 0);
            @endphp
            <button
                type="button"
                wire:key="summary-{{ $category->id }}"
                wire:click="$set('categoryId', {{ $categoryId === $category->id ? 'null' : $category->id }})"
                @class(['card border text-start transition hover:border-primary', 'border-primary ring-1 ring-primary' => $categoryId === $category->id, 'border-base-300' => $categoryId !== $category->id])
            >
                <div class="card-body gap-1 p-4">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold">{{ $category->name }}</h3>
                        <span class="text-xs text-base-content/60">{{ $row->students ?? 0 }} siswa</span>
                    </div>
                    <div class="text-xs text-base-content/60">Tagihan</div>
                    <div class="font-mono text-sm">{{ \Illuminate\Support\Number::rupiah($total) }}</div>
                    <div class="text-xs text-base-content/60">Diterima</div>
                    <div class="font-mono text-sm text-success">{{ \Illuminate\Support\Number::rupiah($received) }}</div>
                    <div class="text-xs text-base-content/60">Tunggakan, {{ $row->outstanding_students ?? 0 }} siswa</div>
                    <div class="font-mono text-sm text-error">{{ \Illuminate\Support\Number::rupiah($total - $received) }}</div>
                    <progress class="progress progress-primary mt-1" value="{{ $received }}" max="{{ max($total, 1) }}"></progress>
                </div>
            </button>
        @endforeach
    </div>

    <div class="mb-4 flex flex-wrap gap-2">
        <label class="input input-sm w-56">
            <x-icon name="magnifying-glass" class="size-4 opacity-60" />
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="Cari siswa / NIS" />
        </label>
        <select class="select select-sm w-40" wire:model.live="categoryId" aria-label="Kategori">
            <option value="">Semua kategori</option>
            @foreach ($this->categories as $category)
                <option value="{{ $category->id }}" wire:key="filter-category-{{ $category->id }}">{{ $category->name }}</option>
            @endforeach
        </select>
        <select class="select select-sm w-40" wire:model.live="status" aria-label="Status">
            <option value="">Semua status</option>
            @foreach (\App\Enums\BillStatus::cases() as $statusOption)
                <option value="{{ $statusOption->value }}" wire:key="filter-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
            @endforeach
        </select>
        <select class="select select-sm w-44" wire:model.live="classroomId" aria-label="Kelas">
            <option value="">Semua kelas</option>
            @foreach ($this->classrooms as $classroom)
                <option value="{{ $classroom->id }}" wire:key="filter-classroom-{{ $classroom->id }}">{{ $classroom->name }} ({{ $classroom->level->code }})</option>
            @endforeach
        </select>
    </div>

    @if ($this->selectableCount > 0)
        <div class="mb-4 flex flex-wrap items-center gap-2" x-data>
            <button type="button" class="btn btn-sm" wire:click="selectAllBills" wire:loading.attr="disabled" wire:target="selectAllBills">
                Centang semua ({{ $this->selectableCount }} tagihan di semua halaman)
            </button>
            <button type="button" class="btn btn-sm btn-ghost" x-cloak x-show="$wire.selectedBillIds.length > 0" x-on:click="$wire.selectedBillIds = []">
                Hapus centang
            </button>
            @unless ($this->showsCancelledOnly)
                <button type="button" class="btn btn-sm btn-warning" wire:key="open-cancellation" wire:click="openCancellation" x-bind:disabled="$wire.selectedBillIds.length === 0">
                    Batalkan tagihan (<span x-text="$wire.selectedBillIds.length">{{ count($selectedBillIds) }}</span>)
                </button>
            @endunless
            <button type="button" class="btn btn-sm btn-error" wire:key="open-deletion" wire:click="openDeletion" x-bind:disabled="$wire.selectedBillIds.length === 0">
                Hapus permanen (<span x-text="$wire.selectedBillIds.length">{{ count($selectedBillIds) }}</span>)
            </button>
            <span class="text-xs text-base-content/60">Hanya tagihan yang belum dibayar atau dicicil yang bisa dicentang.</span>
        </div>
    @endif

    <div class="overflow-x-auto rounded-box border border-base-300">
        <table class="table table-sm">
            <thead>
                <tr>
                    @if ($this->canManage)
                        <th class="w-8"><span class="sr-only">Pilih</span></th>
                    @endif
                    <th>Siswa</th>
                    <th>Kelas</th>
                    <th>Tagihan</th>
                    <th class="text-end">Nominal</th>
                    <th class="text-end">Dibayar</th>
                    <th class="text-end">Sisa</th>
                    <th>Jatuh tempo</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->bills as $bill)
                    <tr wire:key="bill-{{ $bill->id }}">
                        @if ($this->canManage)
                            <td>
                                @if ($this->showsCancelledOnly ? ! $bill->allocations_exists : ($bill->status === \App\Enums\BillStatus::Unpaid && ! $bill->pending_amount))
                                    <input type="checkbox" class="checkbox checkbox-sm" value="{{ $bill->id }}" wire:model="selectedBillIds" aria-label="Pilih {{ $bill->description }} {{ $bill->student->name }}" />
                                @endif
                            </td>
                        @endif
                        <td>
                            <a href="{{ route('billing.student', $bill->student) }}" class="link link-hover font-medium" wire:navigate>{{ $bill->student->name }}</a>
                            @unless ($this->activeLevel)
                                <span class="badge badge-outline badge-xs">{{ $bill->level->code }}</span>
                            @endunless
                        </td>
                        <td>{{ $bill->student->currentEnrollment?->classroom->name ?? '-' }}</td>
                        <td>{{ $bill->description }}</td>
                        <td class="text-end font-mono">
                            {{ \Illuminate\Support\Number::rupiah($bill->netAmount()) }}
                            @if ($bill->discount_amount > 0)
                                <div class="text-xs text-base-content/60 line-through">{{ \Illuminate\Support\Number::rupiah($bill->amount) }}</div>
                            @endif
                        </td>
                        <td class="text-end font-mono">{{ \Illuminate\Support\Number::rupiah($bill->paid_amount) }}</td>
                        <td class="text-end font-mono">{{ \Illuminate\Support\Number::rupiah($bill->remainingAmount()) }}</td>
                        <td @class(['text-error font-medium' => $bill->isOverdue()])>{{ $bill->due_date?->translatedFormat('j M Y') ?? '-' }}</td>
                        <td>
                            <span class="badge badge-sm {{ $bill->status->badgeClass() }}">{{ $bill->status->label() }}</span>
                            @if ($bill->pending_amount > 0)
                                <span class="badge badge-sm badge-warning badge-outline">Menunggu verifikasi</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $this->canManage ? 9 : 8 }}" class="py-8 text-center text-base-content/60">Tidak ada tagihan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->bills->links() }}</div>

    @if ($this->canManage)
        <x-modal name="bills-cancel" title="Batalkan tagihan terpilih">
            <form wire:submit="cancelSelectedBills" class="space-y-4">
                <p class="text-sm"><strong>{{ count($selectedBillIds) }} tagihan</strong> akan dibatalkan.</p>
                <p class="text-sm text-base-content/70">Tagihan yang dibatalkan tetap tersimpan sebagai riwayat dan tidak bisa diaktifkan kembali.</p>
                <x-input wire:model="cancellationReason" label="Alasan pembatalan" required />
                <div class="modal-action">
                    <button type="button" class="btn" x-on:click="$el.closest('dialog').close()">Kembali</button>
                    <button type="submit" class="btn btn-error" wire:loading.attr="disabled" wire:target="cancelSelectedBills">Batalkan tagihan</button>
                </div>
            </form>
        </x-modal>

        <x-modal name="bills-delete" title="Hapus permanen tagihan terpilih">
            <form wire:submit="deleteSelectedBills" class="space-y-4">
                <p class="text-sm"><strong>{{ count($selectedBillIds) }} tagihan</strong> akan dihapus permanen dan tidak bisa dikembalikan.</p>
                <p class="text-sm text-base-content/70">Tagihan yang memiliki riwayat pembayaran, termasuk pembayaran yang ditolak atau dibatalkan, akan dilewati.</p>
                <div class="modal-action">
                    <button type="button" class="btn" x-on:click="$el.closest('dialog').close()">Kembali</button>
                    <button type="submit" class="btn btn-error" wire:loading.attr="disabled" wire:target="deleteSelectedBills">Hapus permanen</button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
