<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\ProgramDetails;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProgramController extends Controller
{
    private const MANAGE = [Role::ROLE_PROGRAM];

    private const VIEW = [Role::ROLE_PROGRAM, Role::ROLE_TRAINER, Role::ROLE_ASSIGN_PROGRAM];

    public function index(): JsonResponse
    {
        $actor = $this->programActor();

        if ($actor->user_type === 'member') {
            $ids = ProgramDetails::where('user_id', $actor->id)->pluck('program_id');

            return response()->json(['data' => Program::whereIn('id', $ids)->latest()->get()]);
        }

        $this->authorizeProvider($actor->service_provider_id, self::VIEW);

        return response()->json([
            'data' => Program::where('service_provider_id', $actor->service_provider_id)->latest()->get(),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $actor = $this->programActor();
        $this->authorizeProvider($actor->service_provider_id, self::MANAGE);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $program = Program::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'service_provider_id' => $actor->service_provider_id,
            'created_by' => $actor->id,
            'admin' => $actor->id,
            'enrollment_code' => Str::upper(Str::random(8)),
        ]);

        return response()->json([
            'data' => $program,
            'message' => 'Program created successfully.',
        ], 201);
    }

    public function read(Request $request): JsonResponse
    {
        $actor = $this->programActor();
        $program = Program::findOrFail($request->input('id'));

        $enrolled = ProgramDetails::where('user_id', $actor->id)->where('program_id', $program->id)->exists();
        if (! $enrolled) {
            $this->authorizeProvider($program->service_provider_id, self::VIEW);
        }

        return response()->json(['data' => $program]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->programActor();

        $request->validate([
            'id' => ['required', 'integer', 'exists:programs,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $program = Program::findOrFail($request->input('id'));
        $this->authorizeProvider($program->service_provider_id, self::MANAGE);

        $program->update(array_filter(
            $request->only(['name', 'description']),
            fn ($value) => $value !== null
        ));

        return response()->json([
            'data' => $program,
            'message' => 'Program updated successfully.',
        ]);
    }

    public function delete(Request $request): JsonResponse
    {
        $this->programActor();

        $request->validate(['id' => ['required', 'integer', 'exists:programs,id']]);

        $program = Program::findOrFail($request->input('id'));
        $this->authorizeProvider($program->service_provider_id, self::MANAGE);
        $program->delete();

        return response()->json(['message' => 'Program deleted successfully.']);
    }

    private function programActor(): User
    {
        $actor = $this->actor();
        abort_if($actor->isFitTrackUser(), 403, 'Programs cannot be managed under the FitTrack Admin Provider.');

        return $actor;
    }
}
