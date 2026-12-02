<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Services\ReRegistrationConfiguration;
use Database\Factories\ReRegistrationItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReRegistrationItem extends Model
{
    /** @use HasFactory<ReRegistrationItemFactory> */
    use HasFactory;

    use HasPublicUuid;

    protected $fillable = [
        'registration_id', 'requirement_key', 'label', 'type', 'is_required', 'status', 'value',
        'file_path', 'original_name', 'mime_type', 'verified_by', 'verified_at', 'rejection_reason',
        'definition', 'sort_order', 'drafted_at', 'submitted_at', 'generated_path', 'generated_sha256', 'generated_at',
        'downloaded_source_sha256', 'source_downloaded_at', 'uploaded_source_sha256', 'uploaded_file_sha256', 'upload_source_history',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean', 'value' => 'array', 'definition' => 'array', 'sort_order' => 'integer',
            'verified_at' => 'datetime', 'drafted_at' => 'datetime', 'submitted_at' => 'datetime', 'generated_at' => 'datetime', 'source_downloaded_at' => 'datetime', 'upload_source_history' => 'array',
        ];
    }

    /** @return array<string, mixed> */
    public function definitionData(): array
    {
        if (is_array($this->definition)) {
            $definition = $this->definition;
            if (($definition['schema_version'] ?? 1) < 2 && $this->registration && ! $this->registration->usesNewReRegistrationForm()) {
                $current = collect($this->registration->reRegistrationRequirements())->firstWhere('key', $this->requirement_key);
                if (is_array($current) && array_key_exists('instructions', $current)) {
                    $definition['instructions'] = $current['instructions'];
                }
            }

            return $definition;
        }

        $definition = collect($this->registration?->reRegistrationRequirements() ?? [])
            ->firstWhere('key', $this->requirement_key) ?? [];

        return app(ReRegistrationConfiguration::class)->normalize([array_replace($definition, [
            'key' => $this->requirement_key,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->is_required,
            'active' => true,
        ])])[0];
    }

    public function isAnswerLocked(): bool
    {
        if ($this->status === 'verified') {
            return true;
        }

        $registration = $this->registration;

        return $registration?->usesNewReRegistrationForm()
            && ($this->status === 'submitted' || ($registration->re_registration_submitted_at && ! $this->rejection_reason));
    }

    public function hasAnswer(): bool
    {
        if ($this->type === 'placeholder') {
            return false;
        }

        if (in_array($this->type, ['document', 'file'], true) && ($this->definitionData()['upload_mode'] ?? 'required') !== 'none') {
            return filled($this->file_path);
        }

        $value = $this->value['value'] ?? null;

        return in_array($this->type, ['checklist', 'document', 'file'], true)
            ? in_array($value, [true, 1, '1'], true)
            : ! blank($value);
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
