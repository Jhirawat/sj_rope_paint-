<?php
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
class User extends Authenticatable {
    use Notifiable;
    protected $fillable=['name','email','username','password','pin_hash','must_change_pin','pin_failed_attempts','pin_locked_until','role','is_active'];
    protected $hidden=['password','pin_hash','remember_token'];
    protected $casts=['password'=>'hashed','must_change_pin'=>'boolean','pin_locked_until'=>'datetime','is_active'=>'boolean'];
    /** Sets a random first PIN, different from the others still waiting to be changed. The caller saves the user and shows the PIN once. */
    public function issuePin(): string
    {
        $waiting = self::where('must_change_pin', true)->whereNotNull('pin_hash')->pluck('pin_hash');
        do {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while ($waiting->contains(fn ($hash) => Hash::check($pin, $hash)));
        $this->fill(['pin_hash' => Hash::make($pin), 'must_change_pin' => true, 'pin_failed_attempts' => 0, 'pin_locked_until' => null]);

        return $pin;
    }
    /** Only a super admin may touch a super admin's account. */
    public function canManage(?User $other): bool { return $this->role==='super_admin' || $other?->role!=='super_admin'; }
    /** The roles this person may give to an account. */
    public function assignableRoles(): array { return $this->role==='super_admin' ? ['super_admin','admin','staff'] : ['admin','staff']; }
    /** Working hours, pay rates and VAT are the owner's to change. */
    public function isOwner(): bool { return $this->role==='super_admin'; }
    public function isAdmin(): bool { return in_array($this->role,['staff','admin','super_admin'],true); }
}
