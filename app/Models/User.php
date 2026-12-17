<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'profile_photo',
        'role',
        'sales_manager_id',
        'status',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Relationship: User has created many quotations
     */
    public function quotations()
    {
        return $this->hasMany(Quotation::class, 'created_by');
    }

    /**
     * Relationship: Deals created by User
     */
    public function deals()
    {
        return $this->hasMany(Deal::class, 'created_by');
    }

    /**
     * Relationship: Deals assigned to Sales Executive
     */
    public function assignedDeals()
    {
        return $this->hasMany(Deal::class, 'sales_executive_id');
    }

    /**
     * Relationship: Payment receipts recorded by this User
     */
    public function recordedPayments()
    {
        return $this->hasMany(DealPayment::class, 'recorded_by');
    }

    /**
     * Relationship: Assigned Sales Manager (for Sales Executive users)
     */
    public function salesManager()
    {
        return $this->belongsTo(User::class, 'sales_manager_id');
    }

    /**
     * Relationship: Sales Executives belonging to this Sales Manager's team
     */
    public function teamExecutives()
    {
        return $this->hasMany(User::class, 'sales_manager_id');
    }

    /**
     * Relationship: Payment receipts verified by this User (Accountant/Manager)
     */
    public function verifiedPayments()
    {
        return $this->hasMany(DealPayment::class, 'verified_by');
    }
}

