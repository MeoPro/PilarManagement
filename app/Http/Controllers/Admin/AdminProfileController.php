<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminProfileController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $attendances = $user->adminAttendances()
            ->orderByDesc('attendance_date')
            ->paginate(15, ['*'], 'attendance_page')
            ->withQueryString();
        $activityLogs = ActivityLog::query()
            ->where('user_id', $user->id)
            ->orderByDesc('occurred_at')
            ->paginate(20, ['*'], 'activity_page')
            ->withQueryString();

        return view('admin.profile.show', compact('user', 'attendances', 'activityLogs'));
    }
}
