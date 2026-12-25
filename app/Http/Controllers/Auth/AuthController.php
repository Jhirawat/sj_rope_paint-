<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    public function loginForm(){ return view('auth.login'); }

    public function login(Request $request)
    {
        $data = $request->validate([
            'login'=>'required|string|max:255',
            'password'=>'required|string|max:255',
        ]);
        $login = trim($data['login']);
        $user = User::where('email',$login)->orWhereRaw('LOWER(username) = ?', [strtolower($login)])->first();
        if (!$user || !$user->is_active) {
            return back()->withErrors(['login'=>'ไม่พบบัญชี หรือบัญชีถูกระงับ'])->onlyInput('login');
        }
        $locked = fn () => back()->withErrors(['login'=>'ใส่รหัสผิดหลายครั้ง บัญชีถูกล็อกชั่วคราว กรุณาลองใหม่ใน '.self::LOCK_MINUTES.' นาที'])->onlyInput('login');
        if ($user->pin_locked_until && now()->lessThan($user->pin_locked_until)) {
            return $locked();
        }
        if ($user->pin_locked_until) {
            $user->forceFill(['pin_failed_attempts'=>0,'pin_locked_until'=>null])->save();
        }
        // Counted before the password is checked, so tries sent at the same moment cannot slip past the limit.
        User::whereKey($user->id)->where('pin_failed_attempts','<=',self::MAX_ATTEMPTS)->increment('pin_failed_attempts');
        $attempts = (int) User::whereKey($user->id)->value('pin_failed_attempts');
        if ($attempts > self::MAX_ATTEMPTS) {
            $user->forceFill(['pin_locked_until'=>now()->addMinutes(self::LOCK_MINUTES)])->save();
            return $locked();
        }
        $okPassword = Hash::check($data['password'], $user->password ?? '');
        $okPin = $user->pin_hash && preg_match('/^\d{4,6}$/', $data['password']) && Hash::check($data['password'], $user->pin_hash);
        if ($okPassword || $okPin) {
            User::whereKey($user->id)->update(['pin_failed_attempts'=>0,'pin_locked_until'=>null]);
            Auth::login($user, $request->boolean('remember'));
            $request->session()->regenerate();
            return redirect()->intended(($user->role ?? 'staff')==='staff' ? route('staff.dashboard') : route('admin.dashboard'));
        }
        if ($attempts >= self::MAX_ATTEMPTS) {
            $user->forceFill(['pin_locked_until'=>now()->addMinutes(self::LOCK_MINUTES)])->save();
        }
        return back()->withErrors(['login'=>'Username/PIN หรือ Email/Password ไม่ถูกต้อง'])->onlyInput('login');
    }
    public function logout(Request $request){ Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken(); return redirect('/'); }
}
