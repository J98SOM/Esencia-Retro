<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role_id' => $this->role_id,
            // $this->role devolvería la columna heredada "role" (string), no la relación;
            // por eso se lee la relación explícitamente.
            'role' => $this->whenLoaded('role', function () {
                $rol = $this->resource->getRelation('role');

                return $rol ? ['id' => $rol->id, 'name' => $rol->name] : null;
            }),
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
