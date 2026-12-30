<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Support\ProteccionAdministradores;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Pantalla de usuarios (web). La API equivalente es Api\AuthController. Ningún cambio
 * deja el sistema sin administradores (ProteccionAdministradores).
 */
class UsuarioController extends Controller
{
    public function index()
    {
        $users = User::with('rol')->get(); // la vista usa $u->rol (antes se precargaba 'role' y había una consulta por usuario)
        $roles = Role::all();

        return view('users.index', compact('users', 'roles'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'role_id' => 'required|exists:roles,id',
        ]);
        $data['password'] = Hash::make($data['password']);
        User::create($data);

        return redirect()->route('admin.users')->with('success', 'Usuario creado correctamente.');
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,'.$user->id,
            'password' => 'nullable|string|min:6',
            'role_id' => 'required|exists:roles,id',
        ]);
        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $bloqueado = DB::transaction(function () use ($user, $data) {
            if (ProteccionAdministradores::bloqueaCambioDeRol($user, $data['role_id'])) {
                return true;
            }
            $user->update($data);

            return false;
        });
        if ($bloqueado) {
            return redirect()->route('admin.users')->with('acceso_denegado', ProteccionAdministradores::MENSAJE);
        }

        return redirect()->route('admin.users')->with('success', 'Usuario actualizado correctamente.');
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);
        $bloqueado = DB::transaction(function () use ($user) {
            if (ProteccionAdministradores::bloqueaEliminacion($user)) {
                return true;
            }
            $user->delete();

            return false;
        });
        if ($bloqueado) {
            return redirect()->route('admin.users')->with('acceso_denegado', ProteccionAdministradores::MENSAJE);
        }

        return redirect()->route('admin.users')->with('success', 'Usuario eliminado correctamente.');
    }
}
