<?php

declare(strict_types=1);

namespace OfflineAgency\SpidLaravelTrentino\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\HasMany;

class UserWithRoles extends User
{
    /** @return HasMany<Role, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(Role::class, 'user_id');
    }
}
