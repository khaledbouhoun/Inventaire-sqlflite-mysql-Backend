<?php

namespace App\Models;

use App\Models\GestQr;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    public const ROLE_EMPLOYEE = 'employee';
    public const ROLE_ADMIN = 'admin';
    public const ROLES = [self::ROLE_EMPLOYEE, self::ROLE_ADMIN];

    protected $primaryKey = 'usr_no';
    protected $keyType = 'integer';
    public $incrementing = true;

    public $timestamps = true;

    protected $fillable = [
        'usr_nom',
        'usr_pas',
        'usr_pntg',
        'usr_lemp',
    ];

    protected $hidden = [
        'usr_pas',
        'remember_token',
    ];

    // usr_role is deliberately NOT fillable: it is only changed explicitly
    // (inventory:set-role, or an authenticated administrator).

    public function isAdmin(): bool
    {
        return ($this->usr_role ?? self::ROLE_EMPLOYEE) === self::ROLE_ADMIN;
    }

    // لجعل Laravel يفهم كلمة السر
    public function getAuthPassword()
    {
        return $this->usr_pas;
    }

    // Relations
    public function gestqrs()
    {
        return $this->hasMany(GestQr::class, 'gqr_usr_no', 'usr_no');
    }

    public function lemplacement()
    {
        return $this->belongsTo(Lemplacement::class, 'usr_lemp', 'lemp_no');
    }

    public function pointage()
    {
        return $this->belongsTo(Pointage::class, 'usr_pntg', 'pntg_no');
    }

    public function invontaies()
    {
        return $this->hasMany(Invontaie::class, 'inv_usr_no', 'usr_no');
    }

    public function getUserLempNomAttribute()
    {
        return $this->lemplacement ? $this->lemplacement->lemp_nom : null;
    }

    public function getUserPntgNomAttribute()
    {
        return $this->pointage ? $this->pointage->pntg_nom : null;
    }
}
