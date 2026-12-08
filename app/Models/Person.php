<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\ApiUvs\ApiUvsService;
use App\Support\ParticipantContractAccess;
use Illuminate\Support\Facades\Log;
use App\Jobs\ApiUpdates\PersonApiUpdate;
use App\Models\CourseResult;
use App\Models\CourseRating;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\SoftDeletes;

class Person extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'persons';

    protected static bool $syncLinkedUserPortalRoleEnabled = true;

    protected $fillable = [
        'user_id',
        'person_id',
        'institut_id',
        'person_nr',
        'teilnehmer_nr',
        'teilnehmer_id',
        'role',
        'status',
        'upd_date',
        'nachname',
        'vorname',
        'geschlecht',
        'titel_kennz',
        'nationalitaet',
        'familien_stand',
        'geburt_datum',
        'geburt_name',
        'geburt_land',
        'geburt_ort',
        'lkz',
        'plz',
        'ort',
        'strasse',
        'adresszusatz1',
        'adresszusatz2',
        'plz_pf',
        'postfach',
        'plz_gk',
        'telefon1',
        'telefon2',
        'person_kz',
        'plz_alt',
        'ort_alt',
        'strasse_alt',
        'telefax',
        'kunden_nr',
        'stamm_nr_aa',
        'stamm_nr_bfd',
        'stamm_nr_sons',
        'stamm_nr_kst',
        'kostentraeger',
        'bkz',
        'email_priv',
        'email_cbw',
        'geb_mmtt',
        'org_zeichen',
        'personal_nr',
        'kred_nr',
        'angestellt_von',
        'angestellt_bis',
        'leer',
        'programdata',
        'statusdata',
        'last_api_update',
    ];

    protected $casts = [
        'upd_date' => 'datetime',
        'geburt_datum' => 'date',
        'angestellt_von' => 'datetime',
        'angestellt_bis' => 'datetime',
        'programdata' => 'array',
        'statusdata' => 'array',
        'last_api_update' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::created(function (Person $person) {
            if ($person->person_id) {
                PersonApiUpdate::dispatch($person->id)->afterCommit();
            }
        });

        static::retrieved(function (Person $person) {
            if (! app()->runningInConsole() && $person->person_id && ! $person->trashed()
                && (! $person->last_api_update || $person->last_api_update->lte(now()->subHour()))) {
                $person->apiupdate();
            }
        });

        static::saved(function (Person $person) {
            if (! static::$syncLinkedUserPortalRoleEnabled) {
                return;
            }

            $person->syncLinkedUserPortalRole();

            $originalUserId = $person->getOriginal('user_id');
            if (! empty($originalUserId) && (int) $originalUserId !== (int) $person->user_id) {
                User::find($originalUserId)?->syncPortalRoleFromPersons();
            }
        });

        static::deleted(function (Person $person) {
            if (! static::$syncLinkedUserPortalRoleEnabled) {
                return;
            }

            $person->syncLinkedUserPortalRole();
        });

        static::restored(function (Person $person) {
            if (! static::$syncLinkedUserPortalRoleEnabled) {
                return;
            }

            $person->syncLinkedUserPortalRole();
        });
    }

    public static function withoutUserPortalRoleSync(callable $callback): mixed
    {
        $previous = static::$syncLinkedUserPortalRoleEnabled;
        static::$syncLinkedUserPortalRoleEnabled = false;

        try {
            return $callback();
        } finally {
            static::$syncLinkedUserPortalRoleEnabled = $previous;
        }
    }

    public function apiupdate()
    {
        PersonApiUpdate::dispatch($this->id);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function resolvePortalRoleCandidate(): ?string
    {
        if (! $this->hasPortalIdentity()) {
            return null;
        }

        if ($this->hasValidTutorContract()) {
            return 'tutor';
        }

        if ($this->hasValidParticipantContract()) {
            return 'guest';
        }

        return null;
    }

    public function hasPortalIdentity(): bool
    {
        if (\App\Services\Coaching\Access::hasActiveStatus((array)$this->statusdata)) return true;
        $statusData = is_array($this->statusdata) ? $this->statusdata : [];
        $currentContract = $this->currentParticipantContract();

        $teilnehmerId = data_get($currentContract, 'teilnehmer_id')
            ?? $statusData['teilnehmer_id']
            ?? $this->teilnehmer_id
            ?? data_get($this->programdata, 'teilnehmer_id');
        $mitarbeiterId = $statusData['mitarbeiter_id'] ?? data_get($this->programdata, 'tutor.mitarbeiter_id');

        return ! empty($teilnehmerId) || ! empty($mitarbeiterId);
    }

    public function portalRolePriority(): int
    {
        return match ($this->resolvePortalRoleCandidate()) {
            'tutor' => 2,
            'guest' => 1,
            default => 0,
        };
    }

    public function portalRoleSortTimestamp(
        ?int $openBeforeDays = null,
        ?int $closeAfterDays = null,
        ?Carbon $today = null
    ): int {
        $currentContractEnd = $this->effectiveParticipantContractEnd(
            $this->currentParticipantContract($openBeforeDays, $closeAfterDays, $today)
        );

        if ($currentContractEnd) {
            return $currentContractEnd->endOfDay()->timestamp;
        }

        $programEnd = $this->parsePortalContractDate(data_get($this->programdata, 'vertrag_ende'));
        if ($programEnd) {
            return $programEnd->endOfDay()->timestamp;
        }

        return $this->last_api_update?->timestamp ?? 0;
    }

    public function hasValidTutorContract(): bool
    {
        $statusData = is_array($this->statusdata) ? $this->statusdata : [];
        $vertragKy = strtoupper(trim((string) ($statusData['mitarbeiter_vertrag_ky'] ?? '')));

        return filter_var($statusData['is_tutor'] ?? false, FILTER_VALIDATE_BOOL) || $vertragKy === 'IS';
    }

    public function hasValidParticipantContract(): bool
    {
        if (\App\Services\Coaching\Access::hasActiveStatus((array)$this->statusdata)) return true;
        if ($this->activeParticipantContracts()->isNotEmpty()) {
            return true;
        }

        $statusData = is_array($this->statusdata) ? $this->statusdata : [];
        $status = strtolower(trim((string) ($statusData['status'] ?? '')));

        if ($status !== 'teilnehmer') {
            return false;
        }

        $teilnehmerId = data_get($this->currentParticipantContract(), 'teilnehmer_id')
            ?? $statusData['teilnehmer_id']
            ?? $this->teilnehmer_id
            ?? data_get($this->programdata, 'teilnehmer_id');
        $teilnehmerNr = $statusData['teilnehmer_nr'] ?? $this->teilnehmer_nr ?? data_get($this->programdata, 'teilnehmer_nr');

        if (empty($teilnehmerId) && empty($teilnehmerNr)) {
            return false;
        }

        $today = Carbon::today('Europe/Berlin');
        $vertragEnde = $this->parsePortalContractDate(data_get($this->programdata, 'vertrag_ende'));
        $kuendigZum = $this->parsePortalContractDate(data_get($this->programdata, 'kuendig_zum'));

        if ($kuendigZum && $kuendigZum->endOfDay()->lt($today)) {
            return false;
        }

        if ($vertragEnde && $vertragEnde->endOfDay()->lt($today)) {
            return false;
        }

        return ! empty($this->programdata) || ! empty($statusData);
    }

    public function enrollments()
    {
        return $this->hasMany(CourseParticipantEnrollment::class);
    }

    public function courseResults()
    {
        return $this->hasMany(CourseResult::class, 'person_id');
    }

    public function courseRatings()
    {
        return $this->hasMany(CourseRating::class, 'participant_id');
    }

    public function courses()
    {
        return $this->belongsToMany(Course::class, 'course_participant_enrollments')
            ->using(CourseParticipantEnrollment::class)
            ->withPivot([
                'id','teilnehmer_id','tn_baustein_id','baustein_id',
                'klassen_id','termin_id','vtz','kurzbez_ba',
                'status','is_active','results','notes',
                'source_snapshot','source_last_upd','last_synced_at',
                'deleted_at'
            ])
            ->as('enrollment')
            ->wherePivotNull('deleted_at')
            ->wherePivot('is_active', true);
    }

    /** Kurse, in denen die Person primaerer Tutor ist */
    public function taughtCourses()
    {
        return $this->hasMany(Course::class, 'primary_tutor_person_id');
    }

    protected function syncLinkedUserPortalRole(): void
    {
        if (empty($this->user_id)) {
            return;
        }

        $user = $this->user()->first();
        if (! $user) {
            return;
        }

        $user->syncPortalRoleFromPersons();
    }

    /**
     * Der Vertrag, dessen Kontext das Admin-Portal aktuell verwenden soll.
     * Vor-/Nachlaufzeiten gewähren Zugriff, ein real begonnener neuer Vertrag
     * ersetzt jedoch den älteren Vertragskontext.
     */
    public function currentParticipantContract(
        ?int $openBeforeDays = null,
        ?int $closeAfterDays = null,
        ?Carbon $today = null
    ): ?array {
        return $this->activeParticipantContracts($openBeforeDays, $closeAfterDays, $today)->first();
    }

    protected function activeParticipantContracts(
        ?int $openBeforeDays = null,
        ?int $closeAfterDays = null,
        ?Carbon $today = null
    ): Collection {
        $statusContracts = collect(data_get($this->statusdata, 'vertraege', []))
            ->filter(fn ($vertrag) => is_array($vertrag));

        if ($statusContracts->isEmpty()) {
            return collect();
        }

        if ($openBeforeDays === null || $closeAfterDays === null) {
            $configuredDays = ParticipantContractAccess::configuredDays();
            $openBeforeDays ??= $configuredDays['open_before_days'];
            $closeAfterDays ??= $configuredDays['close_after_days'];
        }

        $currentContract = ParticipantContractAccess::currentContract(
            $statusContracts,
            $openBeforeDays,
            $closeAfterDays,
            $today
        );

        return $currentContract ? collect([$currentContract]) : collect();
    }

    protected function effectiveParticipantContractEnd(?array $vertrag): ?Carbon
    {
        if (! $vertrag) {
            return null;
        }

        $contractEnd = $this->parsePortalContractDate($vertrag['vertrag_ende'] ?? null)
            ?? $this->parsePortalContractDate($vertrag['letzter_tag'] ?? null);
        $cancelledAt = $this->parsePortalContractDate($vertrag['kuendig_zum'] ?? null);

        if ($contractEnd && $cancelledAt) {
            return $contractEnd->lte($cancelledAt) ? $contractEnd : $cancelledAt;
        }

        return $contractEnd ?? $cancelledAt;
    }

    protected function parsePortalContractDate(mixed $value): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }

        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        foreach (['Y-m-d', 'Y/m/d', 'd.m.Y', 'd/m/Y', 'd-m-Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $raw, 'Europe/Berlin')->startOfDay();
            } catch (\Throwable $e) {
                // try next format
            }
        }

        try {
            return Carbon::parse(str_replace('/', '-', $raw), 'Europe/Berlin')->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
