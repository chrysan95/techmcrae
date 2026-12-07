<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    protected $table = 'attendances';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'employee_id', 'attendance_date', 'attendance_hour', 'type', 'status', 'created_at',
        'face_distance', 'matched_employee_id', 'liveness_passed',
        'latitude', 'longitude', 'location_accuracy_m', 'office_distance_m',
        'selfie_path', 'flagged', 'flag_reason',
    ];

    protected $casts = [
        'face_distance'       => 'float',
        'liveness_passed'     => 'boolean',
        'latitude'            => 'float',
        'longitude'           => 'float',
        'location_accuracy_m' => 'float',
        'office_distance_m'   => 'integer',
        'flagged'             => 'boolean',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }
}