<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PinController extends Controller
{
    public function edit(Request $request)
    {
        abort_unless($this->usesPin($request), 403);

        return view('staff.pin');
    }

    public function update(Request $request)
    {
        abort_unless($this->usesPin($request), 403);
        $user = $request->user();
        $data = $request->validate([
            'current_pin' => 'required|string|max:255',
            'pin' => ['bail', 'required', 'string', 'digits:6', 'confirmed', 'different:current_pin', function ($attribute, $value, $fail) {
                $steps = array_map(fn ($i) => (int) $value[$i] - (int) $value[$i - 1], range(1, 5));
                if (count(array_unique($steps)) === 1 && abs($steps[0]) <= 1) {
                    $fail('PIN นี้เดาง่ายเกินไป ห้ามใช้เลขซ้ำหรือเลขเรียงกัน');
                }
            }],
        ], [
            'pin.digits' => 'PIN ใหม่ต้องเป็นตัวเลข 6 หลัก',
            'pin.confirmed' => 'PIN ใหม่ทั้งสองช่องไม่ตรงกัน',
            'pin.different' => 'PIN ใหม่ต้องไม่ซ้ำกับ PIN เดิม',
        ]);
        // Someone who signed in with a password may not know the PIN.
        if (! Hash::check($data['current_pin'], (string) $user->pin_hash) && ! Hash::check($data['current_pin'], $user->password)) {
            return back()->withErrors(['current_pin' => 'PIN ปัจจุบันไม่ถูกต้อง']);
        }
        $user->forceFill(['pin_hash' => Hash::make($data['pin']), 'must_change_pin' => false])->save();
        $request->session()->regenerate();

        return redirect()->route($user->role === 'staff' ? 'staff.dashboard' : 'admin.dashboard')->with('success', 'เปลี่ยน PIN แล้ว ครั้งต่อไปใช้ PIN ใหม่');
    }

    private function usesPin(Request $request): bool
    {
        return $request->user()->role === 'staff' || $request->user()->pin_hash;
    }
}
