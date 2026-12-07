<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\ReRegistrationItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReRegistrationConfigurationInjectionService
{
    private const PRE_ANNOUNCEMENT_STAGES = [
        'data_validation', 'virtual_account', 'payment', 'payment_verification',
        'applicant_card', 'documents', 'document_verification', 'tests', 'selection', 'announcement',
    ];

    public function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isAdmin(), 403);
        app(CertificationAccessService::class)->assertSensitiveOperation($actor, 'inject konfigurasi daftar ulang');
    }

    /** Pin the same unit's published form only; never change the original configuration or stage. */
    public function inject(Registration $registration, User $actor, string $reason): bool
    {
        $this->authorize($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            $this->reject('Alasan inject wajib diisi (maksimal 500 karakter).');
        }

        $changed = DB::transaction(function () use ($registration, $actor, $reason): bool {
            $record = Registration::query()->lockForUpdate()->findOrFail($registration->id);
            $record->assertOperational();
            $beforeAnnouncement = in_array($record->current_stage, self::PRE_ANNOUNCEMENT_STAGES, true);
            $inReRegistration = $record->current_stage === 're_registration';

            if ((! $beforeAnnouncement && ! in_array($record->current_stage, ['waiting_list', 'admission_offer', 're_registration'], true))
                || in_array($record->status, ['enrolled', 'rejected'], true)
                || $record->re_registration_completed_at || $record->enrolled_at) {
                $this->reject('Pendaftaran selesai, ditolak atau sudah enrollment tidak dibuka kembali.');
            }

            if (in_array($record->completionAfterStage(), [...self::PRE_ANNOUNCEMENT_STAGES, 'waiting_list', 'admission_offer'], true)) {
                $this->reject('Konfigurasi awal menetapkan proses selesai sebelum daftar ulang.');
            }

            $configuration = app(UnitConfigurationService::class)->current((int) $record->unit_id);
            if (! $configuration?->post_announcement_enabled) {
                $this->reject('Publikasikan konfigurasi unit dengan proses pasca-pengumuman aktif terlebih dahulu.');
            }

            $requirements = collect(app(ReRegistrationConfiguration::class)->normalize($configuration->re_registration_requirements ?? []))
                ->filter(fn (array $definition): bool => (bool) ($definition['active'] ?? true))
                ->values()->all();

            if ($requirements === []) {
                $this->reject('Konfigurasi terpublikasi tidak memiliki persyaratan daftar ulang aktif.');
            }

            $items = $record->reRegistrationItems()->lockForUpdate()->get();
            $targetByKey = collect($requirements)->keyBy('key');
            $same = (int) $record->re_registration_configuration_id === (int) $configuration->id
                && $record->re_registration_snapshot == $requirements
                && $record->postAnnouncementEnabled();
            $itemsMatch = $items->count() === count($requirements)
                && $items->every(fn (ReRegistrationItem $item): bool => $item->definition == $targetByKey->get($item->requirement_key));

            if ($same && ($inReRegistration ? $itemsMatch : $items->isEmpty())) {
                return false;
            }

            if ($record->re_registration_submitted_at) {
                $this->reject('Daftar ulang sudah dikirim. Konfigurasi tidak diubah.');
            }

            if (! $record->postAnnouncementEnabled() && ! $inReRegistration
                && (! $beforeAnnouncement || $record->announcement?->published_at
                    || $record->announcement?->status === 'published'
                    || $record->admissionOffer || $record->selection?->batch?->status === 'finalized')) {
                $this->reject('Proses pasca-pengumuman tidak dapat diaktifkan pada tahap ini.');
            }

            if ($items->isNotEmpty() && ! $inReRegistration) {
                $this->reject('Persyaratan daftar ulang sudah terbentuk pada tahap lain.');
            }

            foreach ($items as $item) {
                if (! $targetByKey->has($item->requirement_key) || ! $this->isUntouched($item)) {
                    $this->reject('Ada persyaratan lama yang tidak kompatibel atau sudah dikerjakan. Data tidak diubah.');
                }
            }

            $old = $record->only([
                're_registration_configuration_id', 're_registration_snapshot',
                'post_announcement_enabled_override', 're_registration_revision',
            ]);
            $record->update([
                're_registration_configuration_id' => $configuration->id,
                're_registration_snapshot' => $requirements,
                'post_announcement_enabled_override' => true,
                're_registration_revision' => (int) $record->re_registration_revision + 1,
            ]);

            foreach ($requirements as $position => $definition) {
                $item = $items->firstWhere('requirement_key', $definition['key']);
                if (! $item) {
                    continue;
                }
                $placeholder = $definition['type'] === 'placeholder';
                $item->update([
                    'label' => $definition['label'], 'type' => $definition['type'],
                    'is_required' => (bool) $definition['required'],
                    'definition' => $definition, 'sort_order' => $position,
                    'status' => $placeholder ? 'verified' : 'pending',
                    'verified_at' => $placeholder ? ($item->verified_at ?: now()) : null,
                ]);
            }

            if ($inReRegistration) {
                app(ReRegistrationService::class)->initialize($record);
            }

            app(AuditTrail::class)->record('reregistration.configuration_injected', $record,
                oldValues: $old, newValues: $record->only(array_keys($old)),
                metadata: ['reason' => $reason, 'configuration_version' => $configuration->version],
                actor: $actor, description: 'Inject konfigurasi daftar ulang tanpa mengubah versi pendaftaran awal atau tahap');

            return true;
        }, 5);

        $registration->refresh();

        return $changed;
    }

    private function isUntouched(ReRegistrationItem $item): bool
    {
        if ($item->status !== 'pending' && ! ($item->type === 'placeholder' && $item->status === 'verified')) {
            return false;
        }

        foreach ([
            'value', 'file_path', 'original_name', 'mime_type', 'verified_by', 'rejection_reason',
            'drafted_at', 'submitted_at', 'generated_path', 'generated_sha256', 'generated_at',
            'downloaded_source_sha256', 'source_downloaded_at', 'uploaded_source_sha256', 'uploaded_file_sha256',
        ] as $field) {
            if ($item->{$field} !== null) {
                return false;
            }
        }

        return ($item->verified_at === null || $item->type === 'placeholder') && empty($item->upload_source_history);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['configuration' => $message]);
    }
}
