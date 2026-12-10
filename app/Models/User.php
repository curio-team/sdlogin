<?php

namespace App\Models;

use App\Auditing\SecretRedactor;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use OwenIt\Auditing\Auditable as AuditingTrait;
use OwenIt\Auditing\Contracts\Auditable;

class User extends Authenticatable implements OAuthenticatable, Auditable
{
    use HasApiTokens;
    use HasFactory;
    use Notifiable;
    use AuditingTrait;

    public $incrementing = false;

    /**
     * Note: this replaces (not merges with) the global 'audit.exclude' list.
     */
    protected array $auditExclude = [
        'password_force_change',
        'remember_token',
    ];

    /**
     * Password changes are still audited, but the hash itself is never stored in the audit.
     */
    protected array $attributeModifiers = [
        'password' => SecretRedactor::class,
    ];

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->whereDate('date_start', '<', Carbon::now())
            ->whereDate('date_end', '>=', Carbon::now())
            ->orderBy('type')
            ->orderBy('date_start');
    }

    public function groupsWithFuture(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->whereDate('date_end', '>=', Carbon::now())
            ->orderBy('type')
            ->orderBy('date_start');
    }

    public function groupHistory(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->whereDate('date_end', '<', Carbon::now())
            ->orderBy('type')
            ->orderBy('date_start');
    }

    public function allGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class);
    }

    public function getPassword(): mixed
    {
        return $this->password;
    }

    public function isTeacher(): bool
    {
        return $this->type === 'teacher' || $this->type === 'admin';
    }

    public function isAdmin(): bool
    {
        return $this->type === 'admin';
    }

    /**
     * Admins may manage everyone, teachers may only manage students. This prevents
     * a teacher from taking over a colleague's or admin's account by resetting
     * their password.
     */
    public function canManage(User $user): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $this->isTeacher() && ! $user->isTeacher();
    }

    /**
     * The account types this user may create.
     *
     * @return list<string>
     */
    public function creatableUserTypes(): array
    {
        return $this->isAdmin()
            ? ['student', 'teacher', 'admin']
            : ['student', 'teacher'];
    }
}
