<x-filament-panels::page>
    <div class="text-sm text-gray-600 dark:text-gray-300">
        @if ($this->isReadOnly())
            Daftar ulang telah selesai. Anda dapat melihat jawaban dan mengunduh dokumen yang tersimpan.
        @else
            Isi persyaratan daftar ulang sesuai petunjuk. Isian teks disimpan otomatis setiap 30 detik.
            Gunakan Simpan Draft untuk menyimpan berkas dan isian sebelum mengunduh dokumen.
            Setelah dikirim, jawaban menunggu pemeriksaan dan dapat diperbaiki jika ditolak petugas.
        @endif
    </div>

    <form wire:submit="submit">
        @unless ($this->isReadOnly())
            <div wire:poll.30s="autoSave" role="status" aria-live="polite" class="mb-4 text-sm text-gray-500 dark:text-gray-400">
                {{ $draftSaveStatus }}
            </div>
        @endunless

        @error('draft')
            <p role="alert" class="text-sm font-medium text-danger-600">{{ $message }}</p>
        @enderror
        {{ $this->form }}

        @unless ($this->isReadOnly())
            <div class="mt-6 flex flex-wrap justify-end gap-3">
                <x-filament::button type="button" color="gray" icon="heroicon-m-bookmark" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft,submit">
                    Simpan Draft
                </x-filament::button>
                <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:loading.attr="disabled" wire:target="saveDraft,submit">
                    Kirim Daftar Ulang
                </x-filament::button>
            </div>
        @endunless
    </form>
</x-filament-panels::page>
