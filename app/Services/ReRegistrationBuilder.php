<?php

namespace App\Services;

use Closure;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReRegistrationBuilder
{
    public function section(Closure $unitId): Section
    {
        $isDocument = fn (Forms\Get $get): bool => in_array($get('type'), ['file', 'document'], true);

        return Section::make('Daftar Ulang')
            ->description('Berlaku ketika Proses Pasca-Pengumuman aktif. Susun field dan dokumen sesuai kebutuhan unit. Urutan mengikuti daftar ini; field dengan nama kelompok yang sama tampil bersama. Konfigurasi dan template dikunci ketika daftar ulang pendaftar dimulai.')
            ->schema([
                Forms\Components\Repeater::make('re_registration_requirements')
                    ->label('Field dan persyaratan daftar ulang')
                    ->addActionLabel('Tambah field / dokumen')
                    ->default([])
                    ->maxItems(100)
                    ->schema([
                        Forms\Components\Hidden::make('schema_version')->default(2),
                        Forms\Components\Hidden::make('key')
                            ->default(fn (): string => 'reregistration_'.Str::lower(Str::random(10)))
                            ->required(),
                        Forms\Components\TextInput::make('label')->label('Nama field / persyaratan')->maxLength(150)->required(),
                        Forms\Components\Select::make('type')
                            ->label('Jenis')
                            ->options(ReRegistrationConfiguration::types())
                            ->default('text')
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                                $set('schema_version', 2);
                                if ($state === 'placeholder') {
                                    $set('required', false);
                                    $set('verification_mode', 'automatic');
                                } elseif (in_array($state, ['file', 'document', 'payment'], true)) {
                                    $set('verification_mode', 'manual');
                                }
                                if (in_array($state, ['file', 'document'], true)) {
                                    $set('upload_mode', 'required');
                                    $set('required', true);
                                }
                            }),
                        Forms\Components\TextInput::make('group')
                            ->label('Kelompok')
                            ->placeholder('Contoh: Data siswa, Pernyataan, Pembayaran')
                            ->maxLength(100),
                        Forms\Components\Textarea::make('instructions')->label('Petunjuk')->rows(2)->maxLength(2000),
                        Forms\Components\TagsInput::make('options')
                            ->label('Opsi pilihan')
                            ->default([])
                            ->required(fn (Forms\Get $get): bool => in_array($get('type'), ['select', 'multiselect'], true))
                            ->visible(fn (Forms\Get $get): bool => in_array($get('type'), ['select', 'multiselect'], true)),
                        Forms\Components\RichEditor::make('placeholder_content')
                            ->label('Isi keterangan')
                            ->toolbarButtons($this->toolbar())
                            ->maxLength(30000)
                            ->required(fn (Forms\Get $get): bool => $get('type') === 'placeholder')
                            ->visible(fn (Forms\Get $get): bool => $get('type') === 'placeholder')
                            ->columnSpanFull(),
                        $this->booleanDetail('yes', 'Ya'),
                        $this->booleanDetail('no', 'Tidak'),
                        Forms\Components\Select::make('template_mode')
                            ->label('Sumber dokumen')
                            ->options([
                                'none' => 'Tanpa template',
                                'upload' => 'Unggah template PDF / DOCX',
                                'dynamic' => 'Dynamic Document Generator (PDF)',
                            ])
                            ->default('none')
                            ->live()
                            ->required($isDocument)
                            ->visible($isDocument),
                        Forms\Components\Select::make('upload_mode')
                            ->label('Unggah balik oleh pendaftar')
                            ->options([
                                'required' => 'Wajib mengunggah dokumen',
                                'optional' => 'Opsional',
                                'none' => 'Tanpa unggah balik',
                            ])
                            ->helperText('Template dapat diunduh, dicetak, dan ditandatangani sebelum diunggah kembali. Tanpa unggah balik, pendaftar cukup membaca atau mengunduh dokumen.')
                            ->default('required')
                            ->live()
                            ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                                $set('schema_version', 2);
                                $set('required', $state !== 'optional');
                            })
                            ->required($isDocument)
                            ->visible($isDocument),
                        Forms\Components\FileUpload::make('template_path')
                            ->label('File template PDF / DOCX')
                            ->disk(ApplicantFileStorage::PRIVATE_DISK)
                            ->directory(fn (): string => 'templates/'.$unitId())
                            ->visibility('private')
                            ->previewable(false)
                            ->fetchFileInformation(false)
                            ->getUploadedFileUsing(fn (string $file): ?array => $this->templateDetails($file, $unitId()))
                            ->acceptedFileTypes(['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                            ->maxSize((int) config('spmb.uploads.max_kb', 5120))
                            ->required(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'upload')
                            ->visible(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'upload')
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('document_title')
                            ->label('Judul dokumen PDF')
                            ->maxLength(150)
                            ->helperText('Kosongkan untuk memakai nama persyaratan.')
                            ->visible(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'dynamic'),
                        Forms\Components\RichEditor::make('template_content')
                            ->label('Isi template dinamis')
                            ->toolbarButtons($this->toolbar())
                            ->maxLength(30000)
                            ->helperText('Sisipkan variabel dari daftar di bawah. PDF memakai jawaban yang sudah disimpan. Gunakan judul, paragraf, penekanan, dan daftar; gambar dan tabel tidak didukung.')
                            ->required(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'dynamic')
                            ->visible(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'dynamic')
                            ->columnSpanFull(),
                        Forms\Components\Placeholder::make('document_variables')
                            ->label('Variabel yang tersedia')
                            ->content(fn (Forms\Get $get): string => $this->variables($get))
                            ->visible(fn (Forms\Get $get): bool => $isDocument($get) && $get('template_mode') === 'dynamic')
                            ->columnSpanFull(),
                        Forms\Components\Select::make('formats')
                            ->label('Format unggah balik')
                            ->options(['pdf' => 'PDF', 'docx' => 'DOCX', 'jpg' => 'JPG', 'png' => 'PNG'])
                            ->multiple()
                            ->default(['pdf', 'jpg', 'png'])
                            ->required(fn (Forms\Get $get): bool => $isDocument($get) && $get('upload_mode') !== 'none')
                            ->visible(fn (Forms\Get $get): bool => $isDocument($get) && $get('upload_mode') !== 'none'),
                        Forms\Components\Select::make('verification_mode')
                            ->label('Pemeriksaan jawaban')
                            ->options(['manual' => 'Diverifikasi petugas', 'automatic' => 'Otomatis setelah isian valid'])
                            ->default('manual')
                            ->required()
                            ->visible(fn (Forms\Get $get): bool => ! in_array($get('type'), ['file', 'document', 'payment', 'placeholder'], true)),
                        Forms\Components\Placeholder::make('document_verification_notice')
                            ->label('Pemeriksaan')
                            ->content('Dokumen dan informasi pembayaran selalu diverifikasi petugas.')
                            ->visible(fn (Forms\Get $get): bool => in_array($get('type'), ['file', 'document', 'payment'], true)),
                        Forms\Components\Toggle::make('active')->label('Aktif')->default(true),
                        Forms\Components\Toggle::make('required')
                            ->label(fn (Forms\Get $get): string => $isDocument($get) && $get('upload_mode') === 'none' ? 'Wajib konfirmasi telah membaca dokumen' : 'Wajib diisi')
                            ->default(true)
                            ->visible(fn (Forms\Get $get): bool => $get('type') !== 'placeholder'
                                && (! $isDocument($get) || $get('upload_mode') === 'none')),
                    ])
                    ->columns(['default' => 1, 'md' => 2])
                    ->collapsible()
                    ->itemLabel(fn (array $state): string => $state['label'] ?? 'Field baru'),
            ])
            ->collapsible();
    }

    private function booleanDetail(string $answer, string $label): Forms\Components\Fieldset
    {
        return Forms\Components\Fieldset::make('Keterangan saat jawaban '.$label)
            ->schema([
                Forms\Components\Toggle::make('boolean_'.$answer.'_detail_enabled')
                    ->label('Tampilkan keterangan')
                    ->default(false)
                    ->live(),
                Forms\Components\TextInput::make('boolean_'.$answer.'_detail_label')
                    ->label('Label keterangan')
                    ->default('Keterangan')
                    ->maxLength(150)
                    ->required(fn (Forms\Get $get): bool => (bool) $get('boolean_'.$answer.'_detail_enabled'))
                    ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_'.$answer.'_detail_enabled')),
                Forms\Components\Toggle::make('boolean_'.$answer.'_detail_required')
                    ->label('Keterangan wajib diisi')
                    ->default(false)
                    ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_'.$answer.'_detail_enabled')),
            ])
            ->columns(['default' => 1, 'md' => 2])
            ->visible(fn (Forms\Get $get): bool => $get('type') === 'boolean');
    }

    private function templateDetails(string $path, ?int $unitId): ?array
    {
        if (! $unitId || ! str_starts_with($path, 'templates/'.$unitId.'/')
            || str_contains($path, '\\')
            || in_array('..', explode('/', $path), true)
            || in_array('.', explode('/', $path), true)
            || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return null;
        }

        $disk = Storage::disk(ApplicantFileStorage::PRIVATE_DISK);

        return $disk->exists($path)
            ? ['name' => basename($path), 'size' => $disk->size($path), 'type' => 'application/octet-stream']
            : null;
    }

    private function toolbar(): array
    {
        return ['h2', 'h3', 'bold', 'italic', 'bulletList', 'orderedList', 'link', 'undo', 'redo'];
    }

    private function variables(Forms\Get $get): string
    {
        $tokens = ReRegistrationDocumentService::tokenLabels();

        foreach (['custom' => '../../fields', 'rereg' => '../../re_registration_requirements'] as $prefix => $path) {
            foreach ($get($path) ?? [] as $definition) {
                if (! is_array($definition) || ! ($definition['active'] ?? true)
                    || ! is_string($definition['key'] ?? null)
                    || ! preg_match('/^[a-z][a-z0-9_]*$/', $definition['key'])
                    || in_array($definition['type'] ?? null, ['file', 'document', 'placeholder'], true)) {
                    continue;
                }

                $tokens[$prefix.'.'.$definition['key']] = is_string($definition['label'] ?? null)
                    ? $definition['label']
                    : $definition['key'];
                if ($prefix === 'rereg' && ($definition['type'] ?? null) === 'boolean') {
                    $tokens['rereg_detail.'.$definition['key']] = 'Keterangan '.$tokens[$prefix.'.'.$definition['key']];
                }
            }
        }

        return collect($tokens)
            ->map(fn (string $label, string $token): string => $label.': {{ '.$token.' }}')
            ->implode(' · ');
    }
}
