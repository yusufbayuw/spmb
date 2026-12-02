<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReRegistrationConfiguration
{
    private const KEYS = [
        'schema_version', 'key', 'label', 'type', 'active', 'required', 'group', 'instructions',
        'options', 'formats', 'placeholder_content', 'verification_mode',
        'template_mode', 'template_path', 'template_content', 'document_title', 'upload_mode',
        'boolean_yes_detail_enabled', 'boolean_yes_detail_label', 'boolean_yes_detail_required',
        'boolean_no_detail_enabled', 'boolean_no_detail_label', 'boolean_no_detail_required',
    ];

    public static function types(): array
    {
        return [
            'text' => 'Teks',
            'textarea' => 'Teks panjang',
            'number' => 'Angka',
            'date' => 'Tanggal',
            'select' => 'Pilihan tunggal',
            'multiselect' => 'Pilihan jamak',
            'boolean' => 'Ya/Tidak dengan keterangan',
            'checklist' => 'Konfirmasi',
            'file' => 'Dokumen / Template / Generator PDF',
            'placeholder' => 'Keterangan tanpa input',
            'document' => 'Dokumen (konfigurasi lama)',
            'payment' => 'Informasi pembayaran',
            'information' => 'Informasi (konfigurasi lama)',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function normalize(array $definitions): array
    {
        return array_values(array_map(function (mixed $definition): mixed {
            if (! is_array($definition)) {
                return $definition;
            }

            $type = $definition['type'] ?? 'checklist';
            $isFile = in_array($type, ['file', 'document'], true);
            $defaultUploadMode = $isFile
                ? (($definition['required'] ?? false) ? 'required' : 'optional')
                : 'none';
            $extended = ! in_array($type, ['checklist', 'document', 'payment', 'information'], true)
                || ($definition['template_mode'] ?? 'none') !== 'none'
                || ($definition['upload_mode'] ?? $defaultUploadMode) !== $defaultUploadMode
                || filled($definition['group'] ?? null)
                || ($definition['verification_mode'] ?? 'manual') === 'automatic';

            $definition += [
                'schema_version' => $extended ? 2 : 1,
                'type' => 'checklist',
                'active' => true,
                'required' => false,
                'group' => null,
                'instructions' => null,
                'options' => [],
                'formats' => ['pdf', 'docx', 'jpg', 'png'],
                'verification_mode' => 'manual',
                'template_mode' => 'none',
                'template_path' => null,
                'template_content' => null,
                'document_title' => null,
                'upload_mode' => $defaultUploadMode,
                'placeholder_content' => null,
            ];

            if ($extended && in_array($definition['schema_version'], [1, '1'], true)) {
                $definition['schema_version'] = 2;
            }

            foreach (['yes', 'no'] as $answer) {
                $definition += [
                    'boolean_'.$answer.'_detail_enabled' => false,
                    'boolean_'.$answer.'_detail_label' => 'Keterangan',
                    'boolean_'.$answer.'_detail_required' => false,
                ];
            }

            if ($type === 'placeholder') {
                $definition['required'] = false;
                $definition['verification_mode'] = 'automatic';
            }

            if ($isFile && in_array($definition['upload_mode'], ['required', 'optional'], true)) {
                $definition['required'] = $definition['upload_mode'] === 'required';
            }

            return $definition;
        }, $definitions));
    }

    /** @return array<string, array<int, mixed>> */
    public function validationRules(string $prefix = 're_registration_requirements'): array
    {
        $rules = [
            $prefix => ['present', 'array', 'max:100'],
            $prefix.'.*' => ['array:'.implode(',', self::KEYS)],
            $prefix.'.*.schema_version' => ['required', 'integer', Rule::in([1, 2])],
            $prefix.'.*.key' => ['required', 'regex:/^[a-z][a-z0-9_]*$/', 'max:60', 'distinct'],
            $prefix.'.*.label' => ['required', 'string', 'max:150'],
            $prefix.'.*.type' => ['required', Rule::in(array_keys(self::types()))],
            $prefix.'.*.active' => ['required', 'boolean'],
            $prefix.'.*.required' => ['required', 'boolean'],
            $prefix.'.*.group' => ['nullable', 'string', 'max:100'],
            $prefix.'.*.instructions' => ['nullable', 'string', 'max:2000'],
            $prefix.'.*.options' => ['nullable', 'array', 'max:100'],
            $prefix.'.*.options.*' => ['required', 'string', 'max:150'],
            $prefix.'.*.formats' => ['nullable', 'array', 'max:4'],
            $prefix.'.*.formats.*' => ['required', Rule::in(['pdf', 'docx', 'jpg', 'png'])],
            $prefix.'.*.verification_mode' => ['required', Rule::in(['manual', 'automatic'])],
            $prefix.'.*.template_mode' => ['required', Rule::in(['none', 'upload', 'dynamic'])],
            $prefix.'.*.template_path' => ['nullable', 'string', 'max:1024'],
            $prefix.'.*.template_content' => ['nullable', 'string', 'max:30000'],
            $prefix.'.*.document_title' => ['nullable', 'string', 'max:150'],
            $prefix.'.*.upload_mode' => ['required', Rule::in(['none', 'optional', 'required'])],
            $prefix.'.*.placeholder_content' => ['nullable', 'string', 'max:30000'],
        ];

        foreach (['yes', 'no'] as $answer) {
            $rules[$prefix.'.*.boolean_'.$answer.'_detail_enabled'] = ['nullable', 'boolean'];
            $rules[$prefix.'.*.boolean_'.$answer.'_detail_label'] = ['nullable', 'string', 'max:150'];
            $rules[$prefix.'.*.boolean_'.$answer.'_detail_required'] = ['nullable', 'boolean'];
        }

        return $rules;
    }

    /** @return list<array<string, mixed>> */
    public function validate(array $definitions, int $unitId, array $customFields = []): array
    {
        $definitions = Validator::make(
            ['re_registration_requirements' => $this->normalize($definitions)],
            $this->validationRules(),
        )->validate()['re_registration_requirements'];

        foreach ($definitions as $index => $definition) {
            $prefix = 're_registration_requirements.'.$index.'.';
            $type = $definition['type'];
            $isFile = in_array($type, ['file', 'document'], true);

            if (($isFile || $type === 'payment') && $definition['verification_mode'] !== 'manual') {
                throw ValidationException::withMessages([
                    $prefix.'verification_mode' => 'Dokumen dan pembayaran harus diperiksa petugas.',
                ]);
            }

            if (in_array($type, ['select', 'multiselect'], true)) {
                $options = array_map('trim', $definition['options'] ?? []);
                if ($options === [] || in_array('', $options, true) || count($options) !== count(array_unique($options))) {
                    throw ValidationException::withMessages([
                        $prefix.'options' => 'Isi minimal satu pilihan unik dan tidak kosong.',
                    ]);
                }
                $definition['options'] = array_values($options);
            } else {
                $definition['options'] = [];
            }

            if ($type === 'boolean') {
                foreach (['yes', 'no'] as $answer) {
                    if ($definition['boolean_'.$answer.'_detail_enabled'] && blank($definition['boolean_'.$answer.'_detail_label'])) {
                        throw ValidationException::withMessages([
                            $prefix.'boolean_'.$answer.'_detail_label' => 'Label keterangan wajib diisi ketika keterangan diaktifkan.',
                        ]);
                    }
                }
            }

            if ($type === 'placeholder') {
                $definition['placeholder_content'] = app(RegistrationConsentService::class)->sanitizeHtml(
                    mb_encode_numericentity($definition['placeholder_content'] ?? '', [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'),
                );
                if (blank(trim(strip_tags($definition['placeholder_content'])))) {
                    throw ValidationException::withMessages([
                        $prefix.'placeholder_content' => 'Isi keterangan tidak boleh kosong.',
                    ]);
                }
            } else {
                $definition['placeholder_content'] = null;
            }

            if (! $isFile) {
                $definition['template_mode'] = 'none';
                $definition['upload_mode'] = 'none';
            }

            if ($isFile && $definition['upload_mode'] !== 'none' && empty($definition['formats'])) {
                throw ValidationException::withMessages([
                    $prefix.'formats' => 'Pilih minimal satu format dokumen yang dapat diunggah.',
                ]);
            }

            if ($isFile && $definition['upload_mode'] === 'none' && $definition['template_mode'] === 'none') {
                throw ValidationException::withMessages([
                    $prefix.'template_mode' => 'Pilih template unggahan atau generator PDF untuk dokumen tanpa unggah balik.',
                ]);
            }

            if ($definition['template_mode'] === 'upload') {
                $path = $definition['template_path'];
                if (blank($path) || ! str_starts_with($path, 'templates/'.$unitId.'/')) {
                    throw ValidationException::withMessages([
                        $prefix.'template_path' => 'Unggah template PDF/DOCX yang tersimpan pada unit ini.',
                    ]);
                }

                try {
                    app(ApplicantUploadSecurity::class)->inspect($path, ['pdf', 'docx']);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([
                        $prefix.'template_path' => collect($exception->errors())->flatten()->first() ?? 'Template tidak valid.',
                    ]);
                }
            } else {
                $definition['template_path'] = null;
            }

            if ($definition['template_mode'] === 'dynamic') {
                $definition['template_content'] = app(ReRegistrationDocumentService::class)->validateTemplate(
                    $definition['template_content'] ?? '',
                    $customFields,
                    $definitions,
                    $prefix.'template_content',
                );
            } else {
                $definition['template_content'] = null;
            }

            $definitions[$index] = Arr::only($definition, self::KEYS);
        }

        return $definitions;
    }
}
