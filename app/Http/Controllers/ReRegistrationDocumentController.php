<?php

namespace App\Http\Controllers;

use App\Models\ReRegistrationItem;
use App\Models\User;
use App\Services\ApplicantFileStorage;
use App\Services\AuditTrail;
use App\Services\ReRegistrationDocumentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReRegistrationDocumentController extends Controller
{
    public function template(
        Request $request,
        ReRegistrationItem $reRegistrationItem,
        ApplicantFileStorage $storage,
        ReRegistrationDocumentService $documents,
        AuditTrail $audit,
    ): StreamedResponse {
        $this->authorize($request->user(), $reRegistrationItem);
        $definition = $reRegistrationItem->definitionData();
        abort_unless(($definition['template_mode'] ?? 'none') === 'upload', 404);
        $path = (string) ($definition['template_path'] ?? '');
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        abort_unless(
            str_starts_with($path, 'templates/'.$reRegistrationItem->registration->unit_id.'/')
            && ! str_contains($path, '\\')
            && ! preg_match('/[\x00-\x1f\x7f]/', $path)
            && ! in_array('..', explode('/', $path), true)
            && ! in_array('.', explode('/', $path), true)
            && in_array($extension, ['pdf', 'docx'], true),
            404,
        );
        $disk = $storage->privateDisk();
        abort_unless($disk->exists($path), 404);

        $audit->record(
            'reregistration.template_downloaded',
            $reRegistrationItem,
            description: 'Template daftar ulang diunduh',
        );

        return $disk->download($path, $documents->filename($reRegistrationItem, $extension), $this->headers([
            'Content-Type' => $extension === 'pdf'
                ? 'application/pdf'
                : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]));
    }

    public function generated(
        Request $request,
        ReRegistrationItem $reRegistrationItem,
        ReRegistrationDocumentService $documents,
        AuditTrail $audit,
    ): Response {
        $this->authorize($request->user(), $reRegistrationItem);
        abort_unless(($reRegistrationItem->definitionData()['template_mode'] ?? 'none') === 'dynamic', 404);

        $user = $request->user();
        $bytes = $user->isUser() && (int) $reRegistrationItem->registration->user_id === (int) $user->id
            ? $documents->downloadForApplicant($reRegistrationItem, $user)
            : $documents->contents($reRegistrationItem);
        $audit->record(
            'reregistration.document_downloaded',
            $reRegistrationItem,
            metadata: ['frozen' => filled($reRegistrationItem->generated_path)],
            description: 'Dokumen dinamis daftar ulang diunduh',
        );

        return response($bytes, 200, $this->headers([
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$documents->filename($reRegistrationItem).'"',
        ]));
    }

    private function authorize(?User $user, ReRegistrationItem $item): void
    {
        $item->loadMissing(['registration.unit', 'registration.configuration']);
        $registration = $item->registration;
        abort_unless($user?->is_active && $registration, 403);

        if ($user->isAdmin()) {
            return;
        }

        abort_unless($registration->isOperational(), 404);

        if ($user->isTU()) {
            abort_unless(
                (int) $user->unit_id === (int) $registration->unit_id
                && $user->can('view_reregistrationitem'),
                403,
            );

            return;
        }

        abort_unless($user->isUser() && (int) $registration->user_id === (int) $user->id, 403);
        abort_unless(in_array($registration->current_stage, ['re_registration', 'enrollment', 'completed'], true), 403);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function headers(array $headers): array
    {
        return [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            ...$headers,
        ];
    }
}
