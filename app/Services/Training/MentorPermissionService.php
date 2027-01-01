<?php

declare(strict_types=1);

namespace App\Services\Training;

use App\Enums\PositionValidationStatusEnum;
use App\Models\Cts\Member;
use App\Models\Cts\Position;
use App\Models\Cts\PositionValidation;
use App\Models\Mship\Account;
use App\Models\Mship\Qualification;
use App\Models\Training\Mentoring\MentorTrainingPosition;
use App\Models\Training\TrainingPlace\TrainingPlace;
use App\Models\Training\TrainingPosition\TrainingPosition;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MentorPermissionService
{
    public const ALL_CATEGORIES = 'all';

    /** @var array<string, string>|null */
    private ?array $ctsCallsignToCategoryMap = null;

    /** Training places resolved for the current request. */
    private ?Collection $trainingPlaces = null;

    public const ATC_CATEGORY_ROLE_MAP = [
        'OBS to S1 Training' => 'ATC Mentor (OBS)',
        'S2 Training' => 'ATC Mentor (TWR)',
        'S3 Training' => 'ATC Mentor (APP)',
        'C1 Training' => 'ATC Mentor (ENR)',
        'Heathrow GMC' => 'ATC Mentor (Heathrow)',
        'Heathrow AIR' => 'ATC Mentor (Heathrow)',
        'Heathrow APC' => 'ATC Mentor (Heathrow)',
    ];

    public const PILOT_CATEGORY_ROLE_MAP = [
        'P1 Training' => 'P1 Mentor',
        'P2 Training' => 'P2 Mentor',
        'P3 Training' => 'P3 Mentor',
        'P4 Training' => 'P4 Mentor',
        'TFP Training' => 'TFP Mentor',
    ];

    public const ATC_STUDENT_CATEGORY_ROLE_MAP = [
        'OBS to S1 Training' => 'OBS Students',
        'S2 Training' => 'ATC Students (TWR)',
        'S3 Training' => 'ATC Students (APP)',
        'C1 Training' => 'ATC Students (ENR)',
        'Heathrow GMC' => 'ATC Students (Heathrow)',
        'Heathrow AIR' => 'ATC Students (Heathrow)',
        'Heathrow APC' => 'ATC Students (Heathrow)',
    ];

    public const PILOT_STUDENT_CATEGORY_ROLE_MAP = [
        'P1 Training' => 'Pilot Students',
        'P2 Training' => 'Pilot Students',
        'P3 Training' => 'Pilot Students',
        'P4 Training' => 'Pilot Students',
        'TFP Training' => 'TFP Student',
    ];

    public const ATC_TGI_CATEGORY_ROLE_MAP = [
        'OBS to S1 Training' => 'ATC NC Instructor',
        'S2 Training' => 'ATC TWR Instructor',
        'S3 Training' => 'ATC APP Instructor',
        'C1 Training' => 'ATC Enroute Instructor',
        'Heathrow GMC' => 'ATC Heathrow Instructor',
        'Heathrow AIR' => 'ATC Heathrow Instructor',
        'Heathrow APC' => 'ATC Heathrow Instructor',
    ];

    public const PILOT_TGI_CATEGORY_ROLE_MAP = [
        'P1 Training' => 'Pilot Instructor',
        'P2 Training' => 'Pilot Instructor',
        'P3 Training' => 'Pilot Instructor',
        'P4 Training' => 'Pilot Instructor',
        'TFP Training' => 'Pilot Instructor',
    ];

    public const PILOT_CATEGORY_QUALIFICATION_MAP = [
        'P1 Training' => 'PPL',
        'P2 Training' => 'IR',
        'P3 Training' => 'CMEL',
        'P4 Training' => 'ATPL',
        'TFP Training' => 'TFP',
    ];

    public const QUALIFICATION_CTS_POSITION_MAP = [
        'PPL' => 'P1_PPL(A)',
        'IR' => 'P2_SEIR(A)',
        'CMEL' => 'P3_CMEL(A)',
        'ATPL' => 'P4_ATPL(A)',
        'TFP' => 'TFP_FLIGHT',
    ];

    /** Mentor CTS validations when they differ from the student/place callsign. */
    public const QUALIFICATION_CTS_MENTOR_POSITION_MAP = [
        'TFP' => 'TFP',
    ];

    public static function atcCategories(): array
    {
        return array_keys(self::ATC_CATEGORY_ROLE_MAP);
    }

    public static function atcRatingTrainingCategories(): array
    {
        return [
            'OBS to S1 Training',
            'S2 Training',
            'S3 Training',
            'C1 Training',
        ];
    }

    public static function pilotCategories(): array
    {
        return array_keys(self::PILOT_CATEGORY_ROLE_MAP);
    }

    public static function categoryForQualificationCode(string $code): ?string
    {
        return array_flip(self::PILOT_CATEGORY_QUALIFICATION_MAP)[$code] ?? null;
    }

    public function qualificationCodesForCtsCallsign(string $callsign): array
    {
        return array_keys(self::QUALIFICATION_CTS_POSITION_MAP, $callsign, true);
    }

    public static function categoryType(string $category): string
    {
        return in_array($category, self::atcCategories(), true) ? 'atc' : 'pilot';
    }

    public static function roleForCategory(string $category): ?string
    {
        return self::ATC_CATEGORY_ROLE_MAP[$category] ?? self::PILOT_CATEGORY_ROLE_MAP[$category] ?? null;
    }

    public static function studentRoleForCategory(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        return self::ATC_STUDENT_CATEGORY_ROLE_MAP[$category] ?? self::PILOT_STUDENT_CATEGORY_ROLE_MAP[$category] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public static function studentRoleNames(): array
    {
        return collect(self::ATC_STUDENT_CATEGORY_ROLE_MAP)
            ->merge(self::PILOT_STUDENT_CATEGORY_ROLE_MAP)
            ->unique()
            ->values()
            ->all();
    }

    public static function tgiRoleForCategory(string $category): ?string
    {
        return self::ATC_TGI_CATEGORY_ROLE_MAP[$category] ?? self::PILOT_TGI_CATEGORY_ROLE_MAP[$category] ?? null;
    }

    public function getModelClassForCategory(string $category): string
    {
        return self::categoryType($category) === 'atc' ? TrainingPosition::class : Qualification::class;
    }

    public function mentorableBelongsToCategory($mentorable, string $category): bool
    {
        if ($mentorable instanceof TrainingPosition) {
            return $mentorable->category === $category;
        }

        if ($mentorable instanceof Qualification) {
            $allowedCode = self::PILOT_CATEGORY_QUALIFICATION_MAP[$category] ?? null;

            return $allowedCode !== null && $mentorable->code === $allowedCode;
        }

        return false;
    }

    public function accountsWithMentoringInCategoryQuery(string $category): Builder
    {
        $modelClass = $this->getModelClassForCategory($category);

        return Account::query()
            ->whereHas('mentorTrainingPositions', function (Builder $q) use ($category, $modelClass) {
                $q->where('mentorable_type', $modelClass)
                    ->whereHasMorph('mentorable', [$modelClass], function ($query) use ($category, $modelClass) {
                        if ($modelClass === TrainingPosition::class) {
                            $query->where('category', $category);
                        } else {
                            $code = self::PILOT_CATEGORY_QUALIFICATION_MAP[$category] ?? null;
                            $query->where('code', $code);
                        }
                    });
            });
    }

    public function assignToMentorable(Account $account, $mentorable, Account $actor, string $category): void
    {
        MentorTrainingPosition::firstOrCreate([
            'account_id' => $account->id,
            'mentorable_type' => get_class($mentorable),
            'mentorable_id' => $mentorable->id,
        ], [
            'created_by' => $actor->id,
        ]);

        $this->syncCtsAssign($account, $mentorable, $actor);
        $this->syncRole($account, $category);
    }

    public function syncPositionsInCategory(Account $account, string $category, Collection $newIds, Account $actor): void
    {
        if ($newIds->isEmpty()) {
            $this->revokeFromCategory($account, $category);

            return;
        }

        $modelClass = $this->getModelClassForCategory($category);

        $currentPermissions = MentorTrainingPosition::where('account_id', $account->id)
            ->where('mentorable_type', $modelClass)
            ->get()
            ->filter(fn ($permission) => $permission->mentorable && $this->mentorableBelongsToCategory($permission->mentorable, $category));

        $currentPermissions->reject(fn ($p) => $newIds->contains($p->mentorable_id))
            ->each(fn ($p) => $this->revokePermission($p));

        $newIds->each(function ($id) use ($account, $modelClass, $actor, $category) {
            $model = $modelClass::find($id);
            if ($model) {
                $this->assignToMentorable($account, $model, $actor, $category);
            }
        });
    }

    public function revokeFromCategory(Account $account, string $category): void
    {
        $modelClass = $this->getModelClassForCategory($category);

        MentorTrainingPosition::where('account_id', $account->id)
            ->where('mentorable_type', $modelClass)
            ->get()
            ->filter(fn ($permission) => $permission->mentorable && $this->mentorableBelongsToCategory($permission->mentorable, $category))
            ->each(fn ($p) => $this->revokePermission($p));

        $this->syncRole($account, $category);
    }

    protected function revokePermission(MentorTrainingPosition $permission): void
    {
        if ($permission->mentorable) {
            $this->syncCtsRevoke($permission->account, $permission->mentorable);
        }
        $permission->delete();
    }

    private function syncRole(Account $account, string $category): void
    {
        $roleName = self::roleForCategory($category);

        if (! $roleName) {
            return;
        }

        $categoriesSharingRole = array_keys(self::ATC_CATEGORY_ROLE_MAP + self::PILOT_CATEGORY_ROLE_MAP, $roleName, true);

        $hasMentorPermissionsForRole = MentorTrainingPosition::where('account_id', $account->id)
            ->get()
            ->contains(function ($permission) use ($categoriesSharingRole) {
                return collect($categoriesSharingRole)->contains(function ($cat) use ($permission) {
                    return $permission->mentorable && $this->mentorableBelongsToCategory($permission->mentorable, $cat);
                });
            });

        if ($hasMentorPermissionsForRole) {
            if (! $account->hasRole($roleName)) {
                $account->assignRole($roleName);

                Log::info('Mentor role assigned', [
                    'account_id' => $account->id,
                    'role' => $roleName,
                    'category' => $category,
                ]);
            }
        } elseif ($account->hasRole($roleName)) {
            $account->removeRole($roleName);

            Log::info('Mentor role removed', [
                'account_id' => $account->id,
                'role' => $roleName,
                'category' => $category,
            ]);
        }
    }

    private function resolveMember(Account $account): ?Member
    {
        if (! $account->member) {
            Log::error('MentorPermissionService: account has no CTS member model', [
                'account_id' => $account->id,
            ]);

            return null;
        }

        return $account->member;
    }

    public function getCtsCallsignsForMentorable($mentorable): array
    {
        if ($mentorable instanceof TrainingPosition) {
            return $mentorable->cts_positions ?? [];
        }

        if ($mentorable instanceof Qualification) {
            $callsign = self::QUALIFICATION_CTS_POSITION_MAP[$mentorable->code] ?? null;

            return $callsign ? [$callsign] : [];
        }

        return [];
    }

    public function getCtsMentorCallsignsForMentorable($mentorable): array
    {
        if ($mentorable instanceof TrainingPosition) {
            return $mentorable->cts_positions ?? [];
        }

        if ($mentorable instanceof Qualification) {
            $callsign = self::QUALIFICATION_CTS_MENTOR_POSITION_MAP[$mentorable->code]
                ?? self::QUALIFICATION_CTS_POSITION_MAP[$mentorable->code]
                ?? null;

            return $callsign ? [$callsign] : [];
        }

        return [];
    }

    private function syncCtsAssign(Account $account, $mentorable, Account $actor): void
    {
        if (($member = $this->resolveMember($account)) === null) {
            Log::info('Mentor permission sync skipped: member not resolved', [
                'account_id' => $account->id,
            ]);

            return;
        }

        $actorMember = $this->resolveMember($actor);
        $changedBy = $actorMember ? $actorMember->id : $member->id;

        $callsigns = $this->getCtsMentorCallsignsForMentorable($mentorable);

        foreach ($callsigns as $callsign) {
            $ctsPosition = Position::where('callsign', $callsign)->first();

            if (! $ctsPosition) {
                Log::error('MentorPermissionService: CTS position not found', [
                    'callsign' => $callsign,
                    'account_id' => $account->id,
                ]);

                continue;
            }

            $exists = PositionValidation::where('member_id', $member->id)
                ->where('position_id', $ctsPosition->id)
                ->where('status', PositionValidationStatusEnum::Mentor->value)
                ->exists();

            if ($exists) {
                continue;
            }

            PositionValidation::create([
                'member_id' => $member->id,
                'position_id' => $ctsPosition->id,
                'status' => PositionValidationStatusEnum::Mentor->value,
                'changed_by' => $changedBy,
                'date_changed' => now(),
            ]);

            Log::info('Mentor CTS position validation granted', [
                'account_id' => $account->id,
                'member_id' => $member->id,
                'position_id' => $ctsPosition->id,
                'callsign' => $callsign,
                'changed_by' => $changedBy,
            ]);
        }
    }

    private function syncCtsRevoke(Account $account, $mentorable): void
    {
        if (($member = $this->resolveMember($account)) === null) {
            Log::info('Mentor permission sync skipped: member not resolved', [
                'account_id' => $account->id,
            ]);

            return;
        }

        $callsigns = $this->getCtsMentorCallsignsForMentorable($mentorable);

        foreach ($callsigns as $callsign) {
            $ctsPosition = Position::where('callsign', $callsign)->first();

            if (! $ctsPosition) {
                Log::error('MentorPermissionService: CTS position not found', [
                    'callsign' => $callsign,
                    'account_id' => $account->id,
                ]);

                continue;
            }

            $deleted = PositionValidation::where('member_id', $member->id)
                ->where('position_id', $ctsPosition->id)
                ->where('status', PositionValidationStatusEnum::Mentor->value)
                ->delete();

            if ($deleted > 0) {
                Log::info('Mentor CTS position validation revoked', [
                    'account_id' => $account->id,
                    'member_id' => $member->id,
                    'position_id' => $ctsPosition->id,
                    'callsign' => $callsign,
                ]);
            }
        }
    }

    public function getLastMentoredDate(Account $account, string $category)
    {
        $ctsMemberId = DB::connection('cts')
            ->table('members')
            ->where('cid', $account->id)
            ->value('id');

        $callsigns = $this->getAssignedCtsCallsigns($account, $category);

        if (empty($callsigns)) {
            return null;
        }

        $lastMentoredDate = DB::connection('cts')
            ->table('sessions')
            ->where('mentor_id', $ctsMemberId)
            ->whereIn('position', $callsigns)
            ->where('taken', 1)
            ->where('session_done', 1)
            ->whereNull('cancelled_datetime')
            ->max('taken_date');

        if (! $lastMentoredDate) {
            return null;
        }

        return Carbon::parse($lastMentoredDate);
    }

    /**
     * Whether the mentor has an upcoming booked session in the training group.
     */
    public function hasFutureMentoringSession(Account $account, string $category): bool
    {
        $ctsMemberId = DB::connection('cts')
            ->table('members')
            ->where('cid', $account->id)
            ->value('id');

        $callsigns = $this->getAssignedCtsCallsigns($account, $category);

        if ($ctsMemberId === null || empty($callsigns)) {
            return false;
        }

        return DB::connection('cts')
            ->table('sessions')
            ->where('mentor_id', $ctsMemberId)
            ->whereIn('position', $callsigns)
            ->where('taken', 1)
            ->whereNull('filed')
            ->whereNull('cancelled_datetime')
            ->where('noShow', 0)
            ->where(function ($query) {
                $query->whereDate('taken_date', '>', now()->toDateString())
                    ->orWhere(function ($query) {
                        $query->whereDate('taken_date', now()->toDateString())
                            ->where('taken_from', '>', now()->toTimeString());
                    });
            })
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    public function getCtsCallsignToCategoryMap(): array
    {
        if ($this->ctsCallsignToCategoryMap !== null) {
            return $this->ctsCallsignToCategoryMap;
        }

        $map = [];

        TrainingPosition::query()
            ->whereNotNull('category')
            ->get()
            ->each(function (TrainingPosition $position) use (&$map): void {
                foreach ($position->cts_positions ?? [] as $callsign) {
                    $map[$callsign] = $position->category;
                }
            });

        foreach (self::PILOT_CATEGORY_QUALIFICATION_MAP as $category => $qualificationCode) {
            $callsign = self::QUALIFICATION_CTS_POSITION_MAP[$qualificationCode] ?? null;

            if ($callsign !== null) {
                $map[$callsign] = $category;
            }

            $mentorCallsign = self::QUALIFICATION_CTS_MENTOR_POSITION_MAP[$qualificationCode] ?? null;

            if ($mentorCallsign !== null) {
                $map[$mentorCallsign] = $category;
            }
        }

        return $this->ctsCallsignToCategoryMap = $map;
    }

    public function resolveCategoryForCtsCallsign(string $callsign): ?string
    {
        return $this->getCtsCallsignToCategoryMap()[$callsign] ?? null;
    }

    public function getAllCtsCallsignsForCategory(string $category): array
    {
        if (self::categoryType($category) === 'atc') {
            return TrainingPosition::where('category', $category)
                ->get()
                ->flatMap(fn ($tp) => $tp->cts_positions ?? [])
                ->unique()
                ->filter()
                ->values()
                ->toArray();
        }

        $qualCode = self::PILOT_CATEGORY_QUALIFICATION_MAP[$category] ?? null;
        $callsign = $qualCode ? (self::QUALIFICATION_CTS_POSITION_MAP[$qualCode] ?? null) : null;

        return $callsign ? [$callsign] : [];
    }

    /**
     * @param  array<int, string>  $categories
     * @return array<int, string>
     */
    public function getAllCtsCallsignsForCategories(array $categories): array
    {
        return collect($categories)
            ->flatMap(fn (string $category) => $this->getAllCtsCallsignsForCategory($category))
            ->unique()
            ->filter()
            ->values()
            ->toArray();
    }

    public function studentAccountIdsForCallsigns(array $callsigns): array
    {
        return $this->trainingPlacesForCallsigns($callsigns)
            ->pluck('account_id')
            ->map(fn ($accountId): int => (int) $accountId)
            ->unique()
            ->values()
            ->all();
    }

    public function trainingPlacesForCallsigns(array $callsigns): Collection
    {
        if ($callsigns === []) {
            return collect();
        }

        return $this->allTrainingPlaces()
            ->filter(fn (TrainingPlace $place): bool => array_intersect($place->trainableCtsPositions(), $callsigns) !== [])
            ->values();
    }

    private function allTrainingPlaces(): Collection
    {
        return $this->trainingPlaces ??= TrainingPlace::query()->with('trainable')->get();
    }

    public function getAssignedCtsCallsigns(Account $account, string $category): array
    {
        $callsigns = collect();

        $account->mentorTrainingPositions
            ->filter(fn ($mtp) => $mtp->mentorable && $this->mentorableBelongsToCategory($mtp->mentorable, $category))
            ->each(function ($mtp) use ($callsigns) {
                if ($mtp->mentorable instanceof TrainingPosition) {
                    $ctsPositions = $mtp->mentorable->cts_positions;
                    if (is_array($ctsPositions)) {
                        $callsigns->push(...$ctsPositions);
                    }
                } elseif ($mtp->mentorable instanceof Qualification) {
                    $map = self::QUALIFICATION_CTS_POSITION_MAP;

                    if (array_key_exists($mtp->mentorable->code, $map)) {
                        $mappedCallsigns = Arr::wrap($map[$mtp->mentorable->code]);
                        $callsigns->push(...$mappedCallsigns);
                    }
                }
            });

        return $callsigns->unique()->filter()->values()->toArray();
    }
}
