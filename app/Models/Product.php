<?php

namespace App\Models;

use App\Models\GestQr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    protected $table = 'products';
    protected $primaryKey = 'prd_no';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;


    protected $fillable = [
        'prd_no',
        'prd_nom',
        'prd_qte',
        'prd_qr',
        'prd_barcode',
    ];

    protected $casts = [
        'prd_no' => 'string',
        'prd_nom' => 'string',
        'prd_qte' => 'float',
        'prd_barcode' => 'string',
    ];

    // Relations
    public function gestqrs()
    {
        return $this->hasMany(GestQr::class, 'gqr_prd_no', 'prd_no');
    }

    public function invontaies()
    {
        return $this->hasMany(Invontaie::class, 'inv_prd_no', 'prd_no');
    }
}
