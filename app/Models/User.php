<?php

namespace App\Models;

use App\Enums\Perfil;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property Perfil $perfil
 * @property bool $ativo
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Pescador|null $pescador
 */
#[Fillable(['name', 'email', 'password', 'perfil', 'ativo'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'perfil' => Perfil::class,
            'ativo' => 'boolean',
        ];
    }

    /**
     * Dados de pescador (só existe quando perfil = pescador).
     */
    public function pescador(): HasOne
    {
        return $this->hasOne(Pescador::class);
    }

    public function isAdmin(): bool
    {
        return $this->perfil === Perfil::Admin;
    }

    public function isOperador(): bool
    {
        return $this->perfil === Perfil::Operador;
    }

    public function isPescador(): bool
    {
        return $this->perfil === Perfil::Pescador;
    }

    /**
     * Uso: User::ativos()->get()
     *
     * @param  Builder<User>  $query
     */
    public function scopeAtivos(Builder $query): void
    {
        $query->where('ativo', true);
    }

    /**
     * Só administradores e operadores (tela Usuários).
     * Uso: User::equipe()->get()
     *
     * @param  Builder<User>  $query
     */
    public function scopeEquipe(Builder $query): void
    {
        $query->whereIn('perfil', array_map(fn (Perfil $p) => $p->value, Perfil::equipe()));
    }

    /**
     * Iniciais do nome (ex.: "Fernando Bordin" => "FB")
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
