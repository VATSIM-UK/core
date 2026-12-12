<?php

namespace App\Models\Events;

use App\Enums\EventChecklistItem;
use App\Models\Atc\Position;
use App\Models\Model;
use App\Models\Mship\Account;
use App\Support\DateFormat;
use App\Support\MemberDisplayName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    use HasFactory;

    /** How every event timestamp is rendered across the admin panel. */
    public const DATETIME_FORMAT = DateFormat::DATETIME;

    protected $fillable = [
        'name',
        'tagline',
        'description',
        'image_url',
        'start',
        'end',
        'rostered',
        'roster_url',
        'publish_bookings_to_vatsim_net',
        'published_at',
        'published_by',
    ];

    protected $casts = [
        'start' => 'datetime',
        'end' => 'datetime',
        'rostered' => 'boolean',
        'publish_bookings_to_vatsim_net' => 'boolean',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Event $event): void {
            if (! $event->rostered) {
                $event->roster_url = null;
            }
        });
    }

    public function positions(): BelongsToMany
    {
        return $this->belongsToMany(Position::class, 'event_positions')->withPivot('vatsim_net_booking_id');
    }

    /**
     * An event can be managed by any number of staff members.
     */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(Account::class, 'event_managers');
    }

    /**
     * @return array<int, string> abbreviated organiser names with CIDs
     */
    public function organiserLabels(): array
    {
        return $this->managers
            ->map(fn (Account $manager): string => MemberDisplayName::abbreviatedWithCid($manager))
            ->all();
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'published_by');
    }

    public function checklistCompletions(): HasMany
    {
        return $this->hasMany(EventChecklistCompletion::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at');
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('end', '>=', now());
    }

    public function scopePast(Builder $query): Builder
    {
        return $query->where('end', '<', now());
    }

    public function isDraft(): bool
    {
        return $this->published_at === null;
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * @return array<int, string> the ticked items, as their enum values
     */
    public function completedChecklistItems(): array
    {
        return $this->checklistCompletions
            ->map(fn (EventChecklistCompletion $completion): string => $completion->item->value)
            ->all();
    }

    public function completionFor(EventChecklistItem $item): ?EventChecklistCompletion
    {
        return $this->checklistCompletions
            ->first(fn (EventChecklistCompletion $completion): bool => $completion->item === $item);
    }

    public function hasCompleted(EventChecklistItem $item): bool
    {
        return $this->completionFor($item) !== null;
    }

    /**
     * @return array<int, string> labels of the outstanding items, in enum order
     */
    public function unpublishedChecklist(): array
    {
        $completed = $this->completedChecklistItems();

        return array_values(array_map(
            fn (EventChecklistItem $item): string => $item->label(),
            array_filter(
                EventChecklistItem::cases(),
                fn (EventChecklistItem $item): bool => ! in_array($item->value, $completed, true),
            ),
        ));
    }
}
