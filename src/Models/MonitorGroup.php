<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Models;

use Awcodes\Vitals\Database\Factories\MonitorGroupFactory;
use Awcodes\Vitals\Vitals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Override;

/**
 * A named set of monitors and the users who belong to it. With the plugin's
 * groups on, a user sees only the monitors in their groups unless the
 * policy's viewAll ability lets them see every monitor.
 *
 * @property-read int $id
 * @property string $name
 * @property-read CarbonImmutable $created_at
 * @property-read CarbonImmutable $updated_at
 * @property-read Collection<int, Monitor> $monitors
 * @property-read Collection<int, Model> $members
 *
 * @method static Builder<static> withMember(Model $user)
 */
final class MonitorGroup extends Model
{
    /** @use HasFactory<MonitorGroupFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @return BelongsToMany<Monitor, $this> */
    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'monitor_group_monitor', 'monitor_group_id', 'monitor_id');
    }

    /** @return BelongsToMany<Model, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Vitals::userModel(), 'monitor_group_user', 'monitor_group_id', 'user_id');
    }

    /**
     * @param  Builder<MonitorGroup>  $query
     * @return Builder<MonitorGroup>
     */
    public function scopeWithMember(Builder $query, Model $user): Builder
    {
        return $query->whereHas('members', fn (Builder $members): Builder => $members->whereKey($user->getKey()));
    }

    protected static function newFactory(): MonitorGroupFactory
    {
        return MonitorGroupFactory::new();
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
