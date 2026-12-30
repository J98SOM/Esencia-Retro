<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Support\Roles;
use Illuminate\Http\Request;

/**
 * Pantalla de roles (web). La API equivalente es Api\RoleController. Los roles del
 * sistema (admin, cocina, mesero) no se renombran ni se eliminan: la autorización
 * depende de su nombre (App\Support\Permisos).
 */
class RolController extends Controller
{
    public function index()
    {
        $roles = Role::all();

        return view('roles.index', compact('roles'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name',
            'description' => 'nullable|string',
        ]);
        Role::create($data);

        return redirect()->route('admin.roles')->with('success', 'Rol creado correctamente.');
    }

    public function update(Request $request, $id)
    {
        $role = Role::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name,'.$role->id,
            'description' => 'nullable|string',
        ]);
        if (Roles::esDeSistema($role->name) && strtolower(trim($data['name'])) !== strtolower(trim($role->name))) {
            return redirect()->route('admin.roles')->with('acceso_denegado', 'Los roles del sistema (admin, cocina, mesero) no se pueden renombrar.');
        }
        $role->update($data);

        return redirect()->route('admin.roles')->with('success', 'Rol actualizado correctamente.');
    }

    public function destroy($id)
    {
        $role = Role::findOrFail($id);
        if (Roles::esDeSistema($role->name)) {
            return redirect()->route('admin.roles')->with('acceso_denegado', 'Los roles del sistema (admin, cocina, mesero) no se pueden eliminar.');
        }
        $role->delete();

        return redirect()->route('admin.roles')->with('success', 'Rol eliminado correctamente.');
    }
}
