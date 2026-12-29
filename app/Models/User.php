<?php

namespace App\Models;

use App\Models\Concerns\BindsNumericIds;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'email', 'password', 'current_band_id'])]
#[Hidden(['password', 'remember_token', 'currentBandRelation'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use BindsNumericIds, HasFactory, Notifiable;

    /** @var list<int>|null */
    private ?array $bandIdsCache = null;

    protected static function booted(): void
    {
        // A band outlives the account unless the account was its only member;
        // its last owner leaving hands the band to its longest-standing member.
        static::deleting(function (User $user) {
            foreach ($user->bands()->withCount('members')->get() as $band) {
                if ($band->members_count === 1) {
                    $band->delete();

                    continue;
                }

                $otherOwner = $band->owners()->where('users.id', '!=', $user->id)->exists();

                if ($band->pivot->role === Band::ROLE_OWNER && ! $otherOwner) {
                    $band->members()
                        ->wherePivot('user_id', '!=', $user->id)
                        ->orderByPivot('created_at')
                        ->first()
                        ?->pivot->update(['role' => Band::ROLE_OWNER]);
                }
            }
        });
    }

    public function bands(): BelongsToMany
    {
        return $this->belongsToMany(Band::class)->withPivot('role')->withTimestamps()->orderBy('bands.name');
    }

    public function currentBandRelation(): BelongsTo
    {
        return $this->belongsTo(Band::class, 'current_band_id');
    }

    /**
     * The band the app is showing. Falls back to the first band the user is
     * in, and creates one named after the user if they have none (new
     * registrations land here).
     */
    public function currentBand(): Band
    {
        return $this->currentBandIfAny() ?? tap($this->createBand($this->name), fn (Band $b) => $this->switchBand($b));
    }

    /**
     * Like currentBand() without creating one, for places that only display
     * it: someone who signed up from an invite shouldn't get a band of their
     * own just by looking at the join page.
     */
    public function currentBandIfAny(): ?Band
    {
        $band = $this->current_band_id && $this->belongsToBand($this->current_band_id)
            ? $this->currentBandRelation
            : null;

        $band ??= $this->bands()->first();

        if ($band && $this->current_band_id !== $band->id) {
            $this->switchBand($band);
        }

        return $band;
    }

    public function switchBand(Band $band): void
    {
        $this->forceFill(['current_band_id' => $band->id])->save();
        $this->setRelation('currentBandRelation', $band);
    }

    /** Create a band with this user as its owner. */
    public function createBand(string $name): Band
    {
        return DB::transaction(function () use ($name) {
            $band = Band::create(['name' => $name]);
            $band->members()->attach($this->id, ['role' => Band::ROLE_OWNER]);
            $this->bandIdsCache = null;

            return $band;
        });
    }

    /** Join a band as a member; a no-op (keeping the role) if already in it. */
    public function joinBand(Band $band): void
    {
        if (! $this->belongsToBand($band)) {
            $band->members()->attach($this->id, ['role' => Band::ROLE_MEMBER]);
            $this->bandIdsCache = null;
        }
    }

    public function forgetBandIds(): void
    {
        $this->bandIdsCache = null;
    }

    /** @return list<int> */
    public function bandIds(): array
    {
        return $this->bandIdsCache ??= $this->bands()->pluck('bands.id')->all();
    }

    public function belongsToBand(Band|int|null $band): bool
    {
        $id = $band instanceof Band ? $band->id : $band;

        return $id !== null && in_array($id, $this->bandIds(), true);
    }

    public function ownsBand(Band $band): bool
    {
        return $this->bands()
            ->whereKey($band->id)
            ->wherePivot('role', Band::ROLE_OWNER)
            ->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
