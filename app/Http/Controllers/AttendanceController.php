<?php
namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->input('date', Attendance::max('attendance_date') ?? now()->toDateString());

        $rows = Attendance::where('attendance_date', $date)->get()->groupBy('employee_id');
        
        $employees = Employee::all()->keyBy('employee_id');
        
        $onLeaveIds = LeaveRequest::where('status','Approved')
            ->whereDate('leave_from','<=',$date)
            ->whereDate('leave_to','>=',$date)
            ->pluck('employee_id')->toArray();

        $records = [];
        foreach ($employees as $emp) {
            $group = $rows->get($emp->employee_id);
            $onLeave = in_array($emp->employee_id, $onLeaveIds);

            $checkIn = $group?->firstWhere('status','Check In');
            $checkOut = $group?->firstWhere('status','Check Out');

            $totalHours = '—';
            if ($checkIn && $checkOut) {
                $ci = Carbon::parse($checkIn->attendance_hour);
                $co = Carbon::parse($checkOut->attendance_hour);
                $diff = abs($ci->diffInMinutes($co, false));
                
                $totalHours = floor($diff / 60) . 'h ' . ($diff % 60) . 'm';
            }

            $status = 'Absent';
            if ($onLeave) $status = 'On Leave';
            elseif ($checkIn) {
                $status = Carbon::parse($checkIn->attendance_hour)->gt(Carbon::parse('10:00:00')) ? 'Late' : 'On Time';
            }

            $verified = $checkIn && $checkIn->liveness_passed;
            $flagged  = ($checkIn && $checkIn->flagged) || ($checkOut && $checkOut->flagged);
            $reasons  = collect([$checkIn?->flag_reason, $checkOut?->flag_reason])->filter()->unique()->implode('; ');

            if (!$checkIn)      { $verify = '—';            $verifyClass = 'none'; }
            elseif ($flagged)   { $verify = 'Flagged';      $verifyClass = 'flagged'; }
            elseif ($verified)  { $verify = 'Face OK';      $verifyClass = 'ok'; }
            else                { $verify = 'Not verified'; $verifyClass = 'none'; }

            $verifyTitle = $checkIn ? trim(implode(' · ', array_filter([
                $checkIn->face_distance !== null ? 'Face distance ' . number_format($checkIn->face_distance, 3) : null,
                $checkIn->office_distance_m !== null ? $checkIn->office_distance_m . ' m from office' : null,
                $reasons ?: null,
            ]))) : '';

            $displayName = $emp->role === 'admin' ? $emp->name . ' (Admin)' : $emp->name;

            $records[] = [
                'employee_id' => $emp->employee_id,
                'name' => $displayName,
                'date' => $date,
                'type' => $checkIn->type ?? 'WFO',
                'check_in' => $checkIn ? Carbon::parse($checkIn->attendance_hour)->format('H:i') : null,
                'check_out' => $checkOut ? Carbon::parse($checkOut->attendance_hour)->format('H:i') : null,
                'total_hours' => $totalHours,
                'status' => $status,
                'verify' => $verify,
                'verify_class' => $verifyClass,
                'verify_title' => $verifyTitle,
                'flagged' => $flagged,
                'selfie_in' => (bool) $checkIn?->selfie_path,
                'selfie_out' => (bool) $checkOut?->selfie_path,
            ];
        }

        $records = collect($records);
        $counts = [
            'wfo' => $records->where('type','WFO')->count(),
            'wfh' => $records->where('type','WFH')->count(),
            'on_time' => $records->where('status','On Time')->count(),
            'late' => $records->where('status','Late')->count(),
            'absent' => $records->where('status','Absent')->count(),
            'on_leave' => $records->where('status','On Leave')->count(),
            'flagged' => $records->where('flagged', true)->count(),
        ];

        return view('admin.attendance', compact('records','counts','date'));
    }

    public function selfie(string $employee, string $date, string $status)
    {
        $row = Attendance::where('employee_id', $employee)
            ->where('attendance_date', $date)
            ->where('status', $status === 'in' ? 'Check In' : 'Check Out')
            ->first();

        abort_unless($row && $row->selfie_path && Storage::disk('local')->exists($row->selfie_path), 404);

        return Storage::disk('local')->response($row->selfie_path);
    }
}