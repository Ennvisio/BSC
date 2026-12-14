<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** One change to a role: who, when and what. Written once, never edited. */
class RoleDefinitionChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['role_definition_id', 'user_id', 'user_name', 'action', 'changes'];

    protected $casts = ['changes' => 'array'];
}
