<?php

namespace App\Livewire\Pengadaan;

use App\Enums\TipeBiaya;
use App\Livewire\Traits\HasNotification;
use App\Models\BisnisArea;
use App\Models\Cabang;
use App\Models\Klaster;
use App\Models\Pengadaan;
use App\Models\Satuan;
use App\Models\Vendor;
use App\Services\FileStorageService;
use App\Services\PengadaanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

class PengadaanForm extends Component
{
    use AuthorizesRequests, HasNotification, WithFileUploads;

    public $pengadaan;

    public $pengadaanId = 0;

    public bool $editMode = false;

    // Form fields
    public $no_pesanan_spk;

    public $nama_pemohon;

    public $tipe_biaya;

    public $nama_project;

    public $no_wbs;

    public $klaster_id;

    public $vendor_id;

    public $bisnis_area_id;

    public $cabang_id;

    public $tanggal_pesanan_spk;

    public $catatan;

    // Item repeater
    public $items = [];

    // Evidence repeater
    public $evidences = [];

    #[On('echo-private:pengadaan.{pengadaanId},PengadaanFileProcessed')]
    public function onFileProcessed(array $data): void
    {
        foreach ($this->evidences as $index => $evidence) {
            if (($evidence['id'] ?? null) === ($data['record_id'] ?? null)) {
                $this->evidences[$index]['file_status'] = $data['status'] ?? null;
            }
        }
    }

    public $deletedEvidenceIds = [];

    public $showRemoveItemModal = false;

    public $removingItemIndex = null;

    public $showRemoveEvidenceModal = false;

    public $removingEvidenceIndex = null;

    public function mount($pengadaan = null): void
    {
        if ($pengadaan) {
            $this->pengadaan = $pengadaan;
            $this->editMode = true;
            $this->pengadaanId = $pengadaan->id;
            $this->authorize('update', $pengadaan);

            $this->fill([
                'no_pesanan_spk' => $pengadaan->no_pesanan_spk,
                'nama_pemohon' => $pengadaan->nama_pemohon,
                'tipe_biaya' => $pengadaan->tipe_biaya?->value,
                'nama_project' => $pengadaan->nama_project,
                'no_wbs' => $pengadaan->no_wbs,
                'klaster_id' => $pengadaan->vendor?->klaster_id,
                'vendor_id' => $pengadaan->vendor_id,
                'bisnis_area_id' => $pengadaan->bisnis_area_id,
                'cabang_id' => $pengadaan->cabang_id,
                'tanggal_pesanan_spk' => $pengadaan->tanggal_pesanan_spk?->format('Y-m-d'),
                'catatan' => $pengadaan->catatan,
            ]);

            $this->items = $pengadaan->items->map(fn ($item) => [
                'id' => $item->id,
                'nama_item' => $item->nama_item,
                'kategori_item_id' => $item->kategori_item_id,
                'qty' => $item->qty,
                'satuan_id' => $item->satuan_id,
                'harga_satuan' => number_format((float) $item->harga_satuan, 0, '.', ''),
            ])->toArray();

            $this->evidences = $pengadaan->evidences->map(fn ($e) => [
                'id' => $e->id,
                'name' => $e->name,
                'file_name' => $e->file_name,
                'file_status' => $e->file_status,
                'file_size' => $e->file_size,
                'file_error' => $e->file_error,
            ])->toArray();
        } else {
            $this->authorize('create', Pengadaan::class);
            $this->tanggal_pesanan_spk = now()->format('Y-m-d');
            $this->cabang_id = Cabang::where('code', 'JKT')->value('id');
        }

        if (empty($this->items)) {
            $this->addItem();
        }
    }

    public function rules()
    {
        return [
            'no_pesanan_spk' => ['nullable', 'string', 'max:50', Rule::unique('pengadaans', 'no_pesanan_spk')->whereNull('deleted_at')->ignore($this->editMode ? $this->pengadaanId : null)],
            'nama_pemohon' => 'required|string|max:150',
            'tipe_biaya' => ['required', Rule::enum(TipeBiaya::class)],
            'nama_project' => ['nullable', 'string', 'max:150', Rule::requiredIf($this->tipe_biaya === TipeBiaya::RabProject->value)],
            'no_wbs' => ['nullable', 'string', 'max:50', Rule::requiredIf($this->tipe_biaya === TipeBiaya::RabProject->value)],
            'klaster_id' => 'nullable|exists:klasters,id',
            'vendor_id' => 'nullable|exists:vendors,id',
            'bisnis_area_id' => ['nullable', 'exists:bisnis_areas,id', Rule::requiredIf($this->tipe_biaya === TipeBiaya::RabProject->value)],
            'cabang_id' => 'nullable|exists:cabangs,id',
            'tanggal_pesanan_spk' => 'nullable|date',
            'catatan' => 'nullable|string|max:2000',
            'items' => ['required', 'array', 'min:1', function ($attribute, $value, $fail) {
                $total = 0;
                foreach ($value as $i => $item) {
                    $subtotal = (int) ($item['qty'] ?? 0) * (float) ($item['harga_satuan'] ?? 0);
                    if ($subtotal > 99999999999999.99) {
                        $fail('Subtotal item #'.($i + 1).' melebihi batas maksimal Rp 99.999.999.999.999,99.');

                        return;
                    }
                    $total += $subtotal;
                }
                if ($total > 99999999999999.99) {
                    $fail('Total biaya melebihi batas maksimal Rp 99.999.999.999.999,99.');
                }
            }],
            'items.*.nama_item' => 'required|string|max:255',
            'items.*.kategori_item_id' => [
                'nullable',
                Rule::exists('kategori_item_vendor', 'kategori_item_id')->where('vendor_id', $this->vendor_id),
            ],
            'items.*.qty' => 'required|integer|min:1',
            'items.*.satuan_id' => 'required|exists:satuans,id',
            'items.*.harga_satuan' => 'required|numeric|min:0|max:99999999999999',
            'evidences.*.name' => 'required|string|max:255',
            'evidences.*.file' => 'nullable|'.file_upload_validation_rule('pengadaan-evidence'),
        ];
    }

    public function messages()
    {
        return [
            'items.*.harga_satuan.max' => 'Harga satuan tidak boleh melebihi Rp 99.999.999.999.999.',
        ];
    }

    public function validationAttributes()
    {
        return [
            'no_pesanan_spk' => 'nomor pesanan/SPK',
            'nama_pemohon' => 'nama pemohon',
            'tipe_biaya' => 'tipe biaya',
            'nama_project' => 'nama project',
            'no_wbs' => 'nomor WBS',
            'klaster_id' => 'klaster vendor',
            'vendor_id' => 'vendor',
            'bisnis_area_id' => 'bisnis area',
            'cabang_id' => 'cabang',
            'tanggal_pesanan_spk' => 'tanggal pesanan/SPK',
            'catatan' => 'catatan',
            'items.*.nama_item' => 'nama item',
            'items.*.kategori_item_id' => 'kategori item',
            'items.*.qty' => 'jumlah',
            'items.*.satuan_id' => 'satuan',
            'items.*.harga_satuan' => 'harga satuan',
            'evidences.*.name' => 'nama evidence',
            'evidences.*.file' => 'file evidence',
        ];
    }

    public function updatedTipeBiaya($value): void
    {
        if ($value !== TipeBiaya::RabProject->value) {
            $this->bisnis_area_id = null;
            $this->nama_project = null;
            $this->no_wbs = null;
        }
    }

    public function getTipeBiayaOptionsProperty(): array
    {
        return collect(TipeBiaya::cases())->map(fn ($t) => [
            'value' => $t->value,
            'label' => $t->label(),
        ])->toArray();
    }

    public function getKlasterOptionsProperty(): array
    {
        return Klaster::active()->orderBy('name')->get()->map(fn ($k) => [
            'value' => $k->id,
            'label' => $k->name,
        ])->toArray();
    }

    public function getVendorOptionsProperty(): array
    {
        if (! $this->klaster_id) {
            return [];
        }

        return Vendor::active()->where('klaster_id', $this->klaster_id)->orderBy('name')->get()->map(fn ($v) => [
            'value' => $v->id,
            'label' => $v->name,
        ])->toArray();
    }

    public function updatedKlasterId(): void
    {
        $this->vendor_id = null;
        $this->resetItemKategoriIds();
    }

    public function updatedVendorId(): void
    {
        // Kategori item tergantung vendor — reset pilihan kategori di semua item
        $this->resetItemKategoriIds();
    }

    private function resetItemKategoriIds(): void
    {
        foreach ($this->items as $index => $item) {
            $this->items[$index]['kategori_item_id'] = null;
        }
    }

    public function getKategoriItemOptionsProperty(): array
    {
        if (! $this->vendor_id) {
            return [];
        }

        return Vendor::find($this->vendor_id)?->kategoriItems()
            ->active()
            ->orderBy('name')
            ->get()
            ->map(fn ($k) => [
                'value' => $k->id,
                'label' => $k->name,
                'sublabel' => $k->code,
            ])
            ->toArray() ?? [];
    }

    public function getCabangOptionsProperty(): array
    {
        return Cabang::active()->orderBy('name')->get()->map(fn ($c) => [
            'value' => $c->id,
            'label' => $c->name,
        ])->toArray();
    }

    public function getBisnisAreaOptionsProperty(): array
    {
        // User tanpa access_all_bisnis_area (admin BA/SM) hanya boleh
        // memilih BA yang di-assign — selaras global scope + service guard.
        $user = auth()->user();

        return BisnisArea::active()
            ->when($user && ! $user->canAccessAllBisnisArea(),
                fn ($q) => $q->whereIn('id', $user->bisnisAreas->pluck('id')))
            ->orderBy('name')->get()->map(fn ($b) => [
                'value' => $b->id,
                'label' => $b->name,
            ])->toArray();
    }

    public function getSatuanOptionsProperty(): array
    {
        return Satuan::active()->orderBy('name')->get()->map(fn ($s) => [
            'value' => $s->id,
            'label' => $s->name,
            'sublabel' => $s->code,
        ])->toArray();
    }

    public function getTotalBiayaProperty(): float
    {
        return collect($this->items)->sum(fn ($item) => (int) ($item['qty'] ?? 0) * (float) ($item['harga_satuan'] ?? 0));
    }

    // ============================================================
    // Item Repeater
    // ============================================================

    public function addItem(): void
    {
        $this->items[] = [
            'id' => null,
            'nama_item' => '',
            'kategori_item_id' => null,
            'qty' => 1,
            'satuan_id' => Satuan::active()->where('code', 'UNIT')->value('id'),
            'harga_satuan' => '',
        ];
    }

    public function confirmRemoveItem($index): void
    {
        $this->removingItemIndex = $index;
        $this->showRemoveItemModal = true;
    }

    public function removeItem(): void
    {
        if ($this->removingItemIndex !== null) {
            unset($this->items[$this->removingItemIndex]);
            $this->items = array_values($this->items);
        }

        $this->removingItemIndex = null;
        $this->showRemoveItemModal = false;
    }

    // ============================================================
    // Evidence Repeater
    // ============================================================

    public function addEvidence(): void
    {
        $this->evidences[] = [
            'id' => null,
            'name' => '',
            'file' => null,
            'file_name' => null,
            'file_status' => null,
            'file_size' => null,
            'file_error' => null,
        ];
    }

    public function confirmRemoveEvidence($index): void
    {
        $this->removingEvidenceIndex = $index;
        $this->showRemoveEvidenceModal = true;
    }

    public function removeEvidence(): void
    {
        $index = $this->removingEvidenceIndex;

        if ($index !== null) {
            if (isset($this->evidences[$index]['id']) && $this->evidences[$index]['id']) {
                $this->deletedEvidenceIds[] = $this->evidences[$index]['id'];
            }

            unset($this->evidences[$index]);
            $this->evidences = array_values($this->evidences);
        }

        $this->removingEvidenceIndex = null;
        $this->showRemoveEvidenceModal = false;
    }

    public function removeEvidenceFile($index): void
    {
        if (isset($this->evidences[$index]['file'])) {
            $this->evidences[$index]['file'] = null;
        }
    }

    public function downloadEvidenceFile($index, FileStorageService $fileStorage)
    {
        $evidence = $this->evidences[$index] ?? null;

        if (! $evidence || ! isset($evidence['id'])) {
            $this->notifyError('Evidence tidak ditemukan.');

            return;
        }

        $record = $this->pengadaan->evidences()->findOrFail($evidence['id']);

        if (! $record->file_path || $record->file_status !== 'completed') {
            $this->notifyError('File belum tersedia untuk diunduh.');

            return;
        }

        return $fileStorage->download($record->file_path, $record->file_name);
    }

    // ============================================================
    // Save
    // ============================================================

    public function save(PengadaanService $service, FileStorageService $fileStorage)
    {
        // Normalisasi string kosong -> null sebelum validasi: unique rule pada
        // no_pesanan_spk tidak boleh membandingkan '' (bentrok dengan baris ''
        // lain di index komposit), dan kolom date menolak ''.
        $this->no_pesanan_spk = ($spk = trim((string) $this->no_pesanan_spk)) === '' ? null : $spk;
        $this->tanggal_pesanan_spk = $this->tanggal_pesanan_spk === '' ? null : $this->tanggal_pesanan_spk;

        try {
            $this->validate();
        } catch (ValidationException $e) {
            $this->notifyValidationError($e);
            throw $e;
        }

        try {
            $data = [
                'no_pesanan_spk' => $this->no_pesanan_spk,
                'nama_pemohon' => $this->nama_pemohon,
                'tipe_biaya' => $this->tipe_biaya,
                'nama_project' => $this->nama_project,
                'no_wbs' => $this->no_wbs,
                'vendor_id' => $this->vendor_id,
                'bisnis_area_id' => $this->bisnis_area_id,
                'cabang_id' => $this->cabang_id,
                'tanggal_pesanan_spk' => $this->tanggal_pesanan_spk,
                'catatan' => $this->catatan,
            ];

            $items = collect($this->items)->map(fn ($item) => [
                'nama_item' => $item['nama_item'],
                'kategori_item_id' => $item['kategori_item_id'] ?: null,
                'qty' => (int) $item['qty'],
                'satuan_id' => $item['satuan_id'],
                'harga_satuan' => (float) $item['harga_satuan'],
            ])->toArray();

            $newEvidences = [];
            foreach ($this->evidences as $evidence) {
                if (isset($evidence['id']) && $evidence['id']) {
                    continue;
                }

                if (! isset($evidence['file']) || ! $evidence['file']) {
                    continue;
                }

                $temp = $fileStorage->storeTemp($evidence['file'], 'pengadaan-evidence');
                $newEvidences[] = [
                    'name' => $evidence['name'],
                    'temp_path' => $temp['path'],
                    'original_name' => $temp['original_name'],
                ];
            }

            if ($this->editMode) {
                $pengadaan = Pengadaan::findOrFail($this->pengadaanId);
                $this->authorize('update', $pengadaan);
                $service->update($pengadaan, $data, $items, $newEvidences, $this->deletedEvidenceIds);
                $this->notifySuccess('Pengadaan berhasil diupdate!');

                return $this->redirect(route('pengadaan.show', $pengadaan), navigate: true);
            } else {
                $this->authorize('create', Pengadaan::class);
                $pengadaan = $service->create($data, $items, $newEvidences);
                $this->notifySuccess('Pengadaan berhasil ditambahkan!');

                return $this->redirect(route('pengadaan.show', $pengadaan), navigate: true);
            }
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk melakukan aksi ini.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function cancel()
    {
        return $this->redirect(route('pengadaan.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.pengadaan.pengadaan-form');
    }
}
