<?php

namespace App\Livewire\Admin;

use App\Jobs\ApiUpdates\PersonApiUpdate;
use App\Models\Mail;
use App\Models\Person;
use App\Models\User;
use App\Services\ApiUvs\ApiUvsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class UserProfile extends Component
{
    #[Locked]
    public $userId;
    public $user;

    public string $uvsTutorPersonId = '';

    #[Locked]
    public ?array $uvsTutorCandidate = null;

    public $showMailModal = false;
    public $mailUserId = null;
    public $mailSubject = '';
    public $mailHeader = '';
    public $mailBody = '';
    public $mailLink = '';

    public function mount($userId)
    {
        Gate::authorize('users.profiles.view');
        $this->userId = $userId;
        $this->loadUser();
    }

    public function loadUser()
    {
        $this->user = User::findOrFail($this->userId);
    }

    public function activateUser()
    {
        if ($this->user && ! $this->user->status) {
            $this->user->update(['status' => true]);
            $this->dispatch('swal:toast', type: 'success', text: 'Benutzer erfolgreich aktiviert.');
        } else {
            $this->dispatch('swal:toast', type: 'info', text: 'Benutzer ist bereits aktiv.');
        }

        $this->loadUser();
    }

    public function deactivateUser()
    {
        if ($this->user && $this->user->status) {
            $this->user->update(['status' => false]);
            $this->dispatch('swal:toast', type: 'success', text: 'Benutzer erfolgreich deaktiviert.');
        } else {
            $this->dispatch('swal:toast', type: 'info', text: 'Benutzer ist bereits inaktiv.');
        }

        $this->loadUser();
    }

    public function deleteUser()
    {
        Gate::authorize('users.edit');

        $user = User::find($this->userId);

        if (! $user) {
            $this->dispatch('swal:toast', type: 'error', text: 'Benutzer wurde nicht gefunden.');
            return $this->redirectRoute('admin.users');
        }

        $detachedPersons = 0;

        try {
            DB::transaction(function () use ($user, &$detachedPersons) {
                $detachedPersons = $user->detachPersons();
                $user->tokens()->delete();
                $user->deleteProfilePhoto();
                $user->delete();
            });
        } catch (\Throwable $e) {
            \Log::error('Benutzer konnte nicht gelöscht werden.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            $this->dispatch('swal:toast', type: 'error', text: 'Benutzer konnte nicht gelöscht werden.');
            return;
        }

        $this->dispatch(
            'swal:toast',
            type: 'success',
            text: "Benutzer wurde gelöscht. {$detachedPersons} Person(en) wurden vom Benutzer entkoppelt."
        );

        return $this->redirectRoute('admin.users');
    }

    public function openMailModal($userId = null)
    {
        if ($userId) {
            $this->dispatch('openMailModal', $userId);
        } else {
            if (count($this->selectedUsers) === 0) {
                $this->dispatch('swal:toast', type: 'info', text: 'Bitte wähle mindestens einen Benutzer aus, um eine Mail zu senden.');
                return;
            }

            $this->dispatch('openMailModal', $this->selectedUsers);
        }
    }

    public function uvsApiUpdate($personId = null)
    {
        $this->loadUser();

        $queuedCount = $this->user->uvsApiUpdate($personId ? (int) $personId : null);

        if ($queuedCount === 1) {
            $this->dispatch('swal:toast', type: 'success', text: 'UVS-Update für die Person wurde in die Queue gestellt.');
        } elseif ($queuedCount > 1) {
            $this->dispatch('swal:toast', type: 'success', text: "UVS-Update für {$queuedCount} Personen wurde in die Queue gestellt.");
        } else {
            $this->dispatch('swal:toast', type: 'error', text: 'Benutzer oder Person für das UVS-Update nicht gefunden.');
        }
    }

    public function previewUvsTutor(ApiUvsService $api): void
    {
        Gate::authorize('users.edit');
        abort_unless(User::findOrFail($this->userId)->role === 'tutor', 403);
        $this->uvsTutorCandidate = null;
        $this->uvsTutorPersonId = trim($this->uvsTutorPersonId);
        $this->validate([
            'uvsTutorPersonId' => ['required', 'max:40', 'regex:/\A[0-9]+-[0-9]+\z/'],
        ], [], ['uvsTutorPersonId' => 'UVS-Personen-ID']);

        $this->uvsTutorCandidate = $this->loadUvsTutor($api, $this->uvsTutorPersonId);
    }

    public function linkUvsTutor(ApiUvsService $api): void
    {
        Gate::authorize('users.edit');
        abort_unless(User::findOrFail($this->userId)->role === 'tutor', 403);

        $candidate = $this->uvsTutorCandidate;
        $this->uvsTutorCandidate = null;
        $personId = trim($this->uvsTutorPersonId);
        if ($candidate === null || $candidate['person_id'] !== $personId || $candidate !== $this->loadUvsTutor($api, $personId)) {
            throw ValidationException::withMessages([
                'uvsTutorPersonId' => 'Bitte die UVS-Person vor dem Verknüpfen erneut prüfen.',
            ]);
        }

        $person = DB::transaction(function () use ($candidate, $personId): Person {
            $user = User::query()->lockForUpdate()->findOrFail($this->userId);
            abort_unless($user->role === 'tutor', 403);

            $person = Person::withoutEvents(fn () => Person::withTrashed()
                ->where('person_id', $personId)->lockForUpdate()->first());

            if ($person?->user_id !== null && (int) $person->user_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'uvsTutorPersonId' => 'Diese UVS-Person gehört bereits zu einem anderen Schulnetz-Konto.',
                ]);
            }

            $person ??= new Person([
                'person_id' => $personId,
                'person_nr' => $candidate['person_nr'],
                'institut_id' => $candidate['institut_id'],
                'vorname' => $candidate['vorname'],
                'nachname' => $candidate['nachname'],
                'role' => 'tutor',
            ]);

            if ($person->user_id === null) {
                $person->user_id = $user->id;
                $person->saveQuietly();
                Log::info('UVS-Dozent einem Schulnetz-Konto zugeordnet.', [
                    'admin_id' => auth()->id(),
                    'user_id' => $user->id,
                    'person_id' => $person->id,
                ]);
            }

            return $person;
        }, 3);

        PersonApiUpdate::dispatch($person->id, withoutCooldown: true);
        $this->reset('uvsTutorPersonId');
        $this->loadUser();
        $this->dispatch('swal:toast', type: 'success', text: 'UVS-Person verknüpft. Der Kursabgleich wurde eingeplant.');
    }

    private function loadUvsTutor(ApiUvsService $api, string $personId): array
    {
        $status = $api->getPersonStatus($personId);
        $data = data_get($status, 'data.data');

        if (($status['ok'] ?? false) !== true || data_get($data, 'person_id') !== $personId
            || ! filter_var(data_get($data, 'is_tutor'), FILTER_VALIDATE_BOOL)
            || trim((string) data_get($data, 'mitarbeiter_id')) === '') {
            throw ValidationException::withMessages([
                'uvsTutorPersonId' => 'UVS konnte für diese Personen-ID keine Dozentenrolle bestätigen.',
            ]);
        }

        $response = $api->getTutorProgramDataByPersonId($personId);
        $program = data_get($response, 'data.data');
        $tutor = data_get($program, 'tutor');

        if (($response['ok'] ?? false) !== true || data_get($tutor, 'person_id') !== $personId
            || ! is_array(data_get($program, 'courses'))) {
            throw ValidationException::withMessages([
                'uvsTutorPersonId' => 'Das Tutorprogramm konnte für diese UVS-Person nicht geladen werden.',
            ]);
        }

        return [
            'person_id' => $personId,
            'person_nr' => (string) $tutor['person_nr'],
            'institut_id' => (string) $tutor['institut_id'],
            'vorname' => (string) ($tutor['vorname'] ?? ''),
            'nachname' => (string) ($tutor['nachname'] ?? ''),
            'mitarbeiter_id' => (string) $data['mitarbeiter_id'],
            'course_count' => count($program['courses']),
        ];
    }

    public function render()
    {
        return view('livewire.admin.user-profile', [
            'user' => $this->user,
        ])->layout('layouts.master');
    }
}
