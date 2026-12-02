<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-300">Pilih pendaftaran untuk mengisi persyaratan daftar ulang atau mengunduh dokumen yang telah tersimpan.</p>
    <div class="space-y-3">
        @foreach ($this->registrations() as $registration)
            <x-filament::section>
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div class="font-medium">{{ $registration->unit->name }} — {{ $registration->full_name }}</div>
                        <div class="text-sm text-gray-500">{{ $registration->registration_number }} · {{ $registration->opening?->academic_year }} · {{ $registration->opening?->studyProgram?->name }} · {{ $registration->stageLabel() }}</div>
                    </div>
                    <x-filament::button tag="a" :href="\App\Filament\Applicant\Pages\ReRegistration::getUrl(['registration' => $registration->uuid])">
                        {{ $registration->current_stage === 're_registration' ? 'Buka Daftar Ulang' : 'Lihat Dokumen dan Jawaban' }}
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
