<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;

class AdminLoginHistoryController extends Controller
{
    public function index(Request $request)
    {
        $query = ActivityLog::with('user')
            ->where('action', 'LOGIN_SUCCESS')
            ->where('module', 'Auth')
            ->whereHas('user', fn ($userQuery) => $userQuery->role('admin'))
            ->orderByDesc('created_at');

        if ($request->filled('admin_id')) {
            $query->where('user_id', $request->input('admin_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }

        $logs = $query->paginate(15)->appends($request->query());
        $admins = User::role('admin')->orderBy('name')->get(['id', 'name', 'email']);

        return view('admin-login-history.index', compact('logs', 'admins'));
    }
}
