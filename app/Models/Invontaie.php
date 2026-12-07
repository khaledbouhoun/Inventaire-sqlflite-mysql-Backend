<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Invontaie extends Model
{
  use HasFactory;

  protected $table = 'invontaie';
  protected $primaryKey = 'inv_no';
  public $incrementing = true;
  protected $keyType = 'integer';
  public $timestamps = false;

  protected $fillable = [
    'inv_lemp_no',
    'inv_pntg_no',
    'inv_usr_no',
    'inv_prd_no',
    'inv_exp',
    'inv_qte',
    'inv_date',
    // Sync / concurrency columns (server-managed, see docs/SYNC_PROTOCOL.md)
    'inv_rev',
    'inv_uuid',
    'inv_client_rev',
    'inv_updated_at',
    'inv_corrected_at',
    'inv_corrected_by',
    'inv_deleted_at',
    'inv_deleted_by',
    'inv_seq',
  ];

  protected $casts = [
    'inv_qte' => 'float',
    'inv_date' => 'datetime',
    'inv_rev' => 'integer',
    'inv_client_rev' => 'integer',
    'inv_lemp_no' => 'integer',
    'inv_pntg_no' => 'integer',
    'inv_usr_no' => 'integer',
    'inv_prd_no' => 'string',
    'inv_updated_at' => 'datetime',
    'inv_corrected_at' => 'datetime',
    'inv_corrected_by' => 'integer',
    'inv_deleted_at' => 'datetime',
    'inv_deleted_by' => 'integer',
    'inv_seq' => 'integer',
  ];

  public function user()
  {
    return $this->belongsTo(User::class, 'inv_usr_no', 'usr_no');
  }

  public function pointage()
  {
    return $this->belongsTo(Pointage::class, 'inv_pntg_no', 'pntg_no');
  }

  public function product()
  {
    return $this->belongsTo(Product::class, 'inv_prd_no', 'prd_no');
  }

  public function lemplacement()
  {
    return $this->belongsTo(Lemplacement::class, 'inv_lemp_no', 'lemp_no');
  }

  public function getInvDateAttribute($value)
  {
    if ($value === null) {
      return null;
    }
    return Carbon::parse($value)->format('Y-m-d H:i:s');
  }

}
