<div class="space-y-4">
    <dl class="space-y-3 text-sm">
        <div>
            <dt class="font-medium">Pendaftar</dt>
            <dd>{{ $item->registration->full_name }} — {{ $item->registration->registration_number }}</dd>
        </div>
        <div>
            <dt class="font-medium">Jawaban</dt>
            <dd class="whitespace-pre-wrap break-words">{{ $answer }}</dd>
        </div>
        @if (filled($item->value['detail'] ?? null))
            <div>
                <dt class="font-medium">Keterangan</dt>
                <dd class="whitespace-pre-wrap break-words">{{ $item->value['detail'] }}</dd>
            </div>
        @endif
        @if ($item->rejection_reason)
            <div>
                <dt class="font-medium">Alasan penolakan</dt>
                <dd class="whitespace-pre-wrap break-words">{{ $item->rejection_reason }}</dd>
            </div>
        @endif
    </dl>

    <div class="flex flex-wrap gap-3">
        @if ($item->file_path)
            <x-filament::button tag="a" :href="route('files.applicant.re-registration.show', [$item, 'download' => 1])" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-down-tray">
                Unduh Berkas Pendaftar
            </x-filament::button>
        @endif
        @if ($templateUrl)
            <x-filament::button tag="a" :href="$templateUrl" target="_blank" rel="noopener noreferrer" color="gray" icon="heroicon-o-document-arrow-down">
                {{ ($item->definitionData()['template_mode'] ?? null) === 'dynamic' ? 'Unduh Dokumen PDF' : 'Unduh Template' }}
            </x-filament::button>
        @endif
    </div>
</div>
