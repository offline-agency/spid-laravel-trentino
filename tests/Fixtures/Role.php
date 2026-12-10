<?php

declare(strict_types=1);

namespace OfflineAgency\SpidLaravelTrentino\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $table = 'test_roles';

    public $timestamps = false;

    protected $guarded = [];
}
