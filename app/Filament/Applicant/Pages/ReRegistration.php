<?php

namespace App\Filament\Applicant\Pages;

use App\Models\Registration;
use App\Services\ConfiguredReRegistrationForm;
use App\Services\ReRegistrationService;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ReRegistration extends Page implements HasForms
{
    use InteractsWithForms;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Daftar Ulang';

    protected static ?string $slug = 'daftar-ulang/{registration}';

    protected static string $view = 'filament.applicant.pages.re-registration';

    #[Locked]
    public Registration $registrationRecord;

    public ?array $data = [];

    #[Locked]
    public ?string $draftSaveStatus = null;

    #[Locked]
    public ?string $lastSavedHash = null;

    #[Locked]
    public int $formRevision = 0;

    public function mount(int|string $registration): void
    {
        abort_unless(Str::isUuid($registration), 404);
        $this->registrationRecord = Registration::query()
            ->where('user_id', auth()->id())
            ->whereHas('unit', fn ($unitQuery) => $unitQuery->operational())
            ->with(['configuration', 'reRegistrationItems'])
            ->where('uuid', $registration)
            ->firstOrFail();
        abort_unless(
            auth()->user()?->is_active
            && $this->registrationRecord->isOperational()
            && in_array($this->registrationRecord->current_stage, ['re_registration', 'enrollment', 'completed'], true),
            403,
        );

        if (! $this->isReadOnly()) {
            app(ReRegistrationService::class)->initialize($this->registrationRecord);
            $this->registrationRecord->load('reRegistrationItems');
        }

        $this->form->fill(app(ConfiguredReRegistrationForm::class)->initialState($this->registrationRecord));
        $this->lastSavedHash = $this->scalarStateHash();
        $this->formRevision = (int) $this->registrationRecord->re_registration_revision;
    }

    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::FiveExtraLarge;
    }

    public function isReadOnly(): bool
    {
        return $this->registrationRecord->current_stage !== 're_registration';
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema(app(ConfiguredReRegistrationForm::class)->schema($this->registrationRecord, $this->isReadOnly()))
            ->statePath('data');
    }

    public function saveDraft(ReRegistrationService $service): void
    {
        $this->authorizeWrite();
        $service->saveDraft($this->registrationRecord, auth()->user(), $this->form->getState(), $this->formRevision);
        $this->draftSaved();

        Notification::make()->title('Draft daftar ulang tersimpan')->success()->send();
    }

    public function autoSave(ReRegistrationService $service): void
    {
        if ($this->isReadOnly() || $this->lastSavedHash === $this->scalarStateHash()) {
            return;
        }

        $this->authorizeWrite();

        try {
            $service->saveDraft($this->registrationRecord, auth()->user(), $this->scalarState(), $this->formRevision);
            $this->draftSaved();
        } catch (ValidationException $exception) {
            $this->draftSaveStatus = collect($exception->errors())->flatten()->first() ?: 'Perubahan belum tersimpan.';
            $this->setErrorBag($exception->errors());
        }
    }

    public function submit(ReRegistrationService $service): void
    {
        $this->authorizeWrite();
        $service->submit($this->registrationRecord, auth()->user(), $this->form->getState(), $this->formRevision);

        Notification::make()->title('Daftar ulang berhasil dikirim')->success()->send();
        $this->redirect(RegistrationStatus::getUrl(['registration' => $this->registrationRecord->uuid]));
    }

    private function authorizeWrite(): void
    {
        $this->registrationRecord = Registration::query()
            ->where('user_id', auth()->id())
            ->with(['configuration', 'reRegistrationItems'])
            ->findOrFail($this->registrationRecord->id);
        abort_unless(auth()->user()?->is_active, 403);
        $this->registrationRecord->assertCurrentStage('re_registration');
    }

    private function draftSaved(): void
    {
        $this->registrationRecord->load('reRegistrationItems');
        $this->formRevision = (int) $this->registrationRecord->re_registration_revision;
        $this->lastSavedHash = $this->scalarStateHash();
        $this->draftSaveStatus = 'Draft tersimpan '.now()->timezone(config('app.timezone'))->format('H:i');
        $this->resetErrorBag();
    }

    private function scalarState(): array
    {
        $state = [];
        $builder = app(ConfiguredReRegistrationForm::class);

        foreach ($this->registrationRecord->reRegistrationItems as $item) {
            $item->setRelation('registration', $this->registrationRecord);

            if ($builder->acceptsUpload($item->definitionData())
                || $item->type === 'placeholder'
                || $item->isAnswerLocked()) {
                continue;
            }

            $state[$item->requirement_key] = $this->data[$item->requirement_key] ?? null;

            if ($item->type === 'boolean') {
                $state['_details'][$item->requirement_key] = $this->data['_details'][$item->requirement_key] ?? null;
            }
        }

        return $state;
    }

    private function scalarStateHash(): string
    {
        return hash('sha256', json_encode($this->scalarState(), JSON_THROW_ON_ERROR));
    }
}
