<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VehicleVariant extends Model
{
    use HasFactory;

    protected $table = 'vehicle_variants';

    protected $fillable = [
        'brand_id',
        'model_id',
        'name',
        'price',
        'previous_price',
        'ex_showroom_price',
        'gujarat_rto',
        'bh_rto',
        'crtm',
        'rto_road_tax',
        'insurance',
        'accessories',
        'amc',
        'ms_rewards',
        'service_charge',
        'model_difference',
        'transportation',
        'fastag_logistics',
        'on_road_price',
        'status',
    ];

    protected $casts = [
        'price' => 'float',
        'previous_price' => 'float',
        'ex_showroom_price' => 'float',
        'gujarat_rto' => 'float',
        'bh_rto' => 'float',
        'crtm' => 'float',
        'rto_road_tax' => 'float',
        'insurance' => 'float',
        'accessories' => 'float',
        'amc' => 'float',
        'ms_rewards' => 'float',
        'service_charge' => 'float',
        'model_difference' => 'float',
        'transportation' => 'float',
        'fastag_logistics' => 'float',
        'on_road_price' => 'float',
    ];

    protected $appends = [
        'calculated_on_road_price',
    ];

    /**
     * Dynamic Accessor: Calculate Total On-Road Price from all breakdown components
     */
    public function getCalculatedOnRoadPriceAttribute(): float
    {
        $csdPrice = (float) ($this->ex_showroom_price > 0 ? $this->ex_showroom_price : ($this->price ?? 0));
        $gujaratRto = (float) ($this->gujarat_rto ?? 0);
        $bhRto = (float) ($this->bh_rto ?? 0);
        $crtm = (float) ($this->crtm ?? 0);
        $insurance = (float) ($this->insurance ?? 0);
        $accessories = (float) ($this->accessories ?? 0);
        $amc = (float) ($this->amc ?? 0);
        $msRewards = (float) ($this->ms_rewards ?? 0);
        $serviceCharge = (float) ($this->service_charge ?? 0);
        $modelDifference = (float) ($this->model_difference ?? 0);
        $transportation = (float) ($this->transportation ?? 0);

        return round(
            $csdPrice + $gujaratRto + $bhRto + $crtm + $insurance + $accessories + $amc + $msRewards + $serviceCharge + $modelDifference + $transportation,
            2
        );
    }

    /**
     * Relationship: Variant belongs to a Brand
     */
    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    /**
     * Relationship: Variant belongs to a Model
     */
    public function model()
    {
        return $this->belongsTo(VehicleModel::class, 'model_id');
    }

    /**
     * Relationship: Variant has many price revision logs
     */
    public function priceLogs()
    {
        return $this->hasMany(VehiclePriceLog::class, 'variant_id')->latest();
    }
}
