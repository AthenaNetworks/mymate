<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateInterfaceRequest;
use App\Http\Resources\InterfaceResource;
use App\Models\Device;
use App\Models\NetworkInterface;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InterfaceController extends Controller
{
    /** A device's interfaces - used by the link binder to pick each end. */
    public function index(Device $device): AnonymousResourceCollection
    {
        return InterfaceResource::collection($device->interfaces()->orderBy('if_index')->get());
    }

    /** How many of a trunk's member ports are meant to be up. All of them is stored as null, so it still means all if one is added. */
    public function update(UpdateInterfaceRequest $request, NetworkInterface $interface): InterfaceResource
    {
        $expected = $request->validated('expected_members');
        $interface->update(['expected_members' => $expected !== null && (int) $expected < $interface->members()->count() ? (int) $expected : null]);

        return new InterfaceResource($interface);
    }
}
