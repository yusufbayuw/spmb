<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\ReRegistrationItem;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Illuminate\Support\Collection;

class ConfiguredReRegistrationForm
{
    /** @return array<Section> */
    public function schema(Registration $registration, bool $readOnly = false): array
    {
        $registration->reRegistrationItems->each(fn (ReRegistrationItem $item): ReRegistrationItem => $item->setRelation('registration', $registration));
        $order = array_flip(array_column($registration->reRegistrationRequirements(), 'key'));
        $items = $registration->reRegistrationItems->sortBy(
            fn (ReRegistrationItem $item): int => $item->sort_order ?? $order[$item->requirement_key] ?? PHP_INT_MAX,
        );

        return $this->sections($items, $registration, $readOnly);
    }

    /** @return array<Section> */
    public function preview(array $definitions): array
    {
        $items = collect($definitions)
            ->filter(fn (array $definition): bool => (bool) ($definition['active'] ?? true))
            ->map(fn (array $definition): ReRegistrationItem => new ReRegistrationItem([
                'requirement_key' => $definition['key'],
                'label' => $definition['label'] ?? 'Persyaratan',
                'type' => $definition['type'] ?? 'checklist',
                'is_required' => (bool) ($definition['required'] ?? false),
                'status' => 'pending',
                'definition' => $definition,
            ]));

        return $this->sections($items, null, false, true);
    }

    public function initialState(Registration $registration): array
    {
        $state = [];

        foreach ($registration->reRegistrationItems as $item) {
            $definition = $item->definitionData();
            $state[$item->requirement_key] = $this->acceptsUpload($definition)
                ? $item->file_path
                : ($item->value['value'] ?? null);

            if ($item->type === 'boolean') {
                $value = $state[$item->requirement_key];
                $state[$item->requirement_key] = $value === null ? null : (string) (int) (bool) $value;
                $state['_details'][$item->requirement_key] = $item->value['detail'] ?? null;
            }
        }

        return $state;
    }

    public function acceptsUpload(array $definition): bool
    {
        return in_array($definition['type'] ?? null, ['document', 'file'], true)
            && ($definition['upload_mode'] ?? 'required') !== 'none';
    }

    public function displayValue(ReRegistrationItem $item): string
    {
        if ($item->type === 'placeholder') {
            return 'Keterangan tanpa input';
        }

        $definition = $item->definitionData();

        if ($this->acceptsUpload($definition)) {
            return $item->file_path ? ($item->original_name ?: 'Berkas tersimpan') : 'Belum diunggah';
        }

        $value = $item->value['value'] ?? null;

        if ($value === null || $value === '' || $value === []) {
            return 'Belum diisi';
        }

        if ($item->type === 'boolean') {
            return in_array($value, [true, 1, '1'], true) ? 'Ya' : 'Tidak';
        }

        if ($item->type === 'checklist' || in_array($item->type, ['document', 'file'], true)) {
            return $value ? 'Sudah dikonfirmasi' : 'Belum dikonfirmasi';
        }

        if (is_array($value)) {
            return implode(', ', array_filter($value, fn (mixed $answer): bool => is_scalar($answer)));
        }

        return is_scalar($value) ? (string) $value : 'Belum diisi';
    }

    public function templateUrl(ReRegistrationItem $item): ?string
    {
        return match ($item->definitionData()['template_mode'] ?? 'none') {
            'upload' => route('files.applicant.re-registration.template', $item),
            'dynamic' => route('files.applicant.re-registration.generated', $item),
            default => null,
        };
    }

    /** @return array<Section> */
    private function sections(Collection $items, ?Registration $registration, bool $readOnly, bool $preview = false): array
    {
        $groups = [];

        foreach ($items as $item) {
            $definition = $item->definitionData();
            $group = trim((string) ($definition['group'] ?? '')) ?: 'Persyaratan Daftar Ulang';
            $groups[$group][] = $this->field($item, $registration, $readOnly, $preview);
        }

        $sections = [];

        foreach ($groups as $label => $fields) {
            $sections[] = Section::make($label)
                ->schema($fields)
                ->columns(['default' => 1, 'md' => 2]);
        }

        return $sections;
    }

    private function field(ReRegistrationItem $item, ?Registration $registration, bool $readOnly, bool $preview): Component
    {
        $definition = $item->definitionData();
        $name = $item->requirement_key;
        $label = $item->label.($item->is_required ? ' (wajib)' : '');
        $disabled = $readOnly || (! $preview && $item->isAnswerLocked());
        $helper = $this->helperText($item, $definition, $preview);

        if ($item->type === 'placeholder') {
            $raw = (string) ($definition['placeholder_content'] ?? '');

            if ($raw !== '' && ! preg_match('/<\/?[a-z][^>]*>/i', $raw)) {
                $raw = '<p>'.nl2br(e($raw), false).'</p>';
            }

            return Placeholder::make('placeholder_'.$name)
                ->label($item->label)
                ->content(view('registration.custom-placeholder', [
                    'content' => app(RegistrationConsentService::class)->sanitizeHtml(
                        mb_encode_numericentity($raw, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'),
                    ),
                    'downloadUrl' => null,
                ]))
                ->helperText($definition['instructions'] ?? null)
                ->columnSpanFull();
        }

        if (in_array($item->type, ['document', 'file'], true)) {
            return $this->documentField($item, $registration, $definition, $label, $helper, $disabled, $preview);
        }

        if ($item->type === 'boolean') {
            $detailName = '_details.'.$name;
            $choice = Select::make($name)
                ->label($label)
                ->helperText($helper)
                ->options(['1' => 'Ya', '0' => 'Tidak'])
                ->native(false)
                ->live()
                ->disabled($disabled)
                ->afterStateUpdated(function (Set $set) use ($detailName): void {
                    $set($detailName, null);
                });

            $detail = Textarea::make($detailName)
                ->label(fn (Get $get): string => app(ConfiguredRegistrationForm::class)->booleanDetailSettings($definition, $get($name))['label'] ?? 'Keterangan')
                ->visible(fn (Get $get): bool => app(ConfiguredRegistrationForm::class)->booleanDetailSettings($definition, $get($name)) !== null)
                ->helperText(fn (Get $get): ?string => (app(ConfiguredRegistrationForm::class)->booleanDetailSettings($definition, $get($name))['required'] ?? false)
                    ? 'Keterangan ini wajib diisi saat mengirim daftar ulang.'
                    : null)
                ->rows(3)
                ->maxLength(5000)
                ->live(onBlur: true)
                ->disabled($disabled)
                ->dehydratedWhenHidden(false);

            return Group::make([$choice, $detail])->columns(1);
        }

        $options = $definition['options'] ?? [];
        $field = match ($item->type) {
            'checklist' => Toggle::make($name)->onColor('success'),
            'information', 'payment' => Textarea::make($name)->rows(3)->maxLength(2000),
            'textarea' => Textarea::make($name)->rows(3)->maxLength(5000),
            'number' => TextInput::make($name)->numeric(),
            'date' => DatePicker::make($name),
            'select', 'multiselect' => Select::make($name)->options(array_combine($options, $options))->multiple($item->type === 'multiselect'),
            default => TextInput::make($name)->maxLength(1000),
        };

        return $field->label($label)->helperText($helper)->disabled($disabled)->live(onBlur: true);
    }

    private function documentField(ReRegistrationItem $item, ?Registration $registration, array $definition, string $label, string $helper, bool $disabled, bool $preview): Group
    {
        $name = $item->requirement_key;
        $components = [];
        $mode = $definition['template_mode'] ?? 'none';

        if ($mode !== 'none') {
            $downloadLabel = $mode === 'dynamic' ? 'Unduh Dokumen PDF' : 'Unduh Template';
            $description = $mode === 'dynamic'
                ? 'Dokumen dibuat dari data tersimpan. Simpan draft, unduh PDF terbaru, lalu unggah kembali dokumen yang sesuai jika diwajibkan. Perubahan isi memerlukan unduhan dan unggahan baru.'
                : 'Unduh template untuk membaca atau mengisi dokumen.';

            if ($preview) {
                $components[] = Placeholder::make('preview_template_'.$name)->label($downloadLabel)->content($description);
            } else {
                $components[] = Actions::make([
                    Action::make('template_'.$name)
                        ->label($downloadLabel.' — '.$item->label)
                        ->icon('heroicon-o-arrow-down-tray')
                        ->url($this->templateUrl($item))
                        ->openUrlInNewTab(),
                ]);
                $components[] = Placeholder::make('template_help_'.$name)->label('')->content($description);
            }
        }

        if (! $this->acceptsUpload($definition)) {
            $components[] = Toggle::make($name)
                ->label('Saya telah membaca '.$label)
                ->helperText($helper.' • Dokumen ini tidak memerlukan unggah balik.')
                ->disabled($disabled)
                ->live();
        } elseif ($preview) {
            $components[] = Placeholder::make('preview_upload_'.$name)
                ->label($label)
                ->content('Unggah dokumen hanya tersedia pada formulir pendaftar.')
                ->helperText($helper);
        } else {
            $formats = $definition['formats'] ?? ['pdf', 'docx', 'jpg', 'png'];
            $mimes = array_values(array_unique(array_map(fn (string $format): string => match ($format) {
                'pdf' => 'application/pdf',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'png' => 'image/png',
                default => 'image/jpeg',
            }, $formats)));

            $components[] = FileUpload::make($name)
                ->label($label)
                ->helperText($helper)
                ->disk(ApplicantFileStorage::PRIVATE_DISK)
                ->directory('re-registration/'.$registration->id)
                ->visibility('private')
                ->previewable(false)
                ->fetchFileInformation(false)
                ->acceptedFileTypes($mimes)
                ->maxSize((int) config('spmb.uploads.max_kb', 5120))
                ->disabled($disabled);

            if ($item->file_path) {
                if ($mode === 'dynamic' && ! $disabled && (! $item->uploaded_source_sha256
                    || $item->uploaded_source_sha256 !== $item->downloaded_source_sha256)) {
                    $components[] = Placeholder::make('upload_revision_notice_'.$name)
                        ->label('Perlu unggah ulang')
                        ->content('Berkas lama belum terikat ke PDF terbaru. Simpan draft, unduh PDF terbaru, dan unggah versi yang sesuai.');
                }
                $components[] = Actions::make([
                    Action::make('existing_'.$name)
                        ->label('Unduh Berkas Tersimpan')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(route('files.applicant.re-registration.show', [$item, 'download' => 1]))
                        ->openUrlInNewTab(),
                ]);
            }
        }

        return Group::make($components)->columns(1);
    }

    private function helperText(ReRegistrationItem $item, array $definition, bool $preview): string
    {
        if (! $preview && ! $item->is_required && $item->isAnswerLocked() && ! $item->hasAnswer()) {
            return collect([$definition['instructions'] ?? null, 'Opsional; tidak diisi pada pengiriman.'])->filter()->implode(' • ');
        }

        $status = $preview ? null : match ($item->status) {
            'verified' => 'Terverifikasi',
            'submitted' => $item->isAnswerLocked()
                ? 'Menunggu verifikasi petugas. Jawaban dikunci selama pemeriksaan.'
                : 'Menunggu verifikasi petugas',
            'rejected' => 'Ditolak: '.($item->rejection_reason ?: 'Silakan perbaiki jawaban dan kirim kembali.'),
            'draft' => 'Draft tersimpan; belum dikirim',
            default => 'Belum dikirim',
        };

        return collect([$definition['instructions'] ?? null, $status])->filter()->implode(' • ');
    }
}
