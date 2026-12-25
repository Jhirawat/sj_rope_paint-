<?php

namespace App\Http\Controllers;

use App\Models\{AttendanceRecord, Employee, User};
use App\Support\PrivatePhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PhotoController extends Controller
{
    public function show(Request $request, string $path)
    {
        abort_unless($this->allowed($request->user(), $path), 403);
        $disk = Storage::disk(PrivatePhotos::DISK);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** Admins open every photo; a worker opens only their own. */
    private function allowed(User $user, string $path): bool
    {
        if (in_array($user->role, ['admin', 'super_admin'], true)) {
            return true;
        }
        $employee = Employee::where('user_id', $user->id)->first();

        return $employee && ($employee->profile_photo === $path
            || $employee->workSegments()->where(fn ($q) => $q->where('start_photo', $path)->orWhere('end_photo', $path))->exists()
            || AttendanceRecord::where('employee_id', $employee->id)
            ->where(fn ($q) => $q->where('check_in_photo', $path)->orWhere('check_out_photo', $path))->exists());
    }
}
