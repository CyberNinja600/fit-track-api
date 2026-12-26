<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\ProgramDetails;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProgramDetailsController extends Controller
{
    private const ENROLL = [Role::ROLE_PROGRAM, Role::ROLE_TRAINER, Role::ROLE_ASSIGN_PROGRAM];

    private const REMOVE = [Role::ROLE_PROGRAM, Role::ROLE_ASSIGN_PROGRAM];

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor();
        abort_if($actor->isFitTrackUser(), 403, 'Programs cannot be managed under the FitTrack Admin Provider.');

        $query = ProgramDetails::query()
            ->with('user:id,name,username')
            ->when($request->input('program_id'), fn ($q, $id) => $q->where('program_id', $id));

        if ($actor->user_type === 'member') {
            $query->where('user_id', $actor->id);
        } else {
            $this->authorizeProvider($actor->service_provider_id, self::ENROLL);
            $query->whereHas('user', fn ($q) => $q->where('service_provider_id', $actor->service_provider_id));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function create(Request $request): JsonResponse
    {
        /** @var User|null $actor */
        $actor = auth('api')->user();
        if ($actor && ($actor->belongsToFitTrackAdmin() || $actor->isFitTrackUser())) {
            return response()->json([
                'message' => 'Programs cannot be created or assigned under the FitTrack Admin Provider.',
            ], 403);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'program_id' => ['required', 'integer', 'exists:programs,id'],
            'start_date' => ['nullable', 'date'],
            'weeks' => ['nullable', 'integer', 'between:0,15'],
            'program_timeline' => ['nullable', 'string'],
            'user_timeline' => ['nullable', 'string'],
            'completion_status' => ['nullable', 'numeric', 'between:0,100'],
        ]);

        $targetUser = User::query()->findOrFail($validated['user_id']);
        if ($targetUser->belongsToFitTrackAdmin() || $targetUser->isFitTrackUser()) {
            return response()->json([
                'message' => 'FitTrack Admin Provider users cannot be enrolled in programs.',
            ], 422);
        }

        $this->authorizeProvider($targetUser->service_provider_id, self::ENROLL);
        $this->rejectForeignProgram((int) $validated['program_id'], $targetUser);

        $programDetails = ProgramDetails::create($validated);

        return response()->json([
            'data' => $programDetails,
            'message' => 'Program details created successfully.',
        ], 201);
    }

    public function read(Request $request): JsonResponse
    {
        $programDetails = ProgramDetails::findOrFail($request->input('id'));
        if ((int) $programDetails->user_id !== $this->actor()->id) {
            $this->authorizeProvider($programDetails->user->service_provider_id, self::ENROLL);
        }

        return response()->json(['data' => $programDetails->unsetRelation('user')]);
    }

    public function delete(Request $request): JsonResponse
    {
        /** @var User|null $actor */
        $actor = auth('api')->user();
        if ($actor && ($actor->belongsToFitTrackAdmin() || $actor->isFitTrackUser())) {
            return response()->json([
                'message' => 'Programs cannot be managed under the FitTrack Admin Provider.',
            ], 403);
        }

        $request->validate([
            'id' => ['required', 'integer', 'exists:program_details,id'],
        ]);
        $programDetails = ProgramDetails::findOrFail($request->input('id'));
        $this->authorizeProvider($programDetails->user->service_provider_id, self::REMOVE);
        $programDetails->delete();

        return response()->json([
            'message' => 'Program details deleted successfully.',
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        /** @var User|null $actor */
        $actor = auth('api')->user();
        if ($actor && ($actor->belongsToFitTrackAdmin() || $actor->isFitTrackUser())) {
            return response()->json([
                'message' => 'Programs cannot be managed under the FitTrack Admin Provider.',
            ], 403);
        }

        $request->validate([
            'id' => ['required', 'integer', 'exists:program_details,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'start_date' => ['nullable', 'date'],
            'weeks' => ['nullable', 'integer', 'between:0,15'],
            'program_timeline' => ['nullable', 'string'],
            'user_timeline' => ['nullable', 'string'],
            'completion_status' => ['nullable', 'numeric', 'between:0,100'],
        ]);

        $programDetails = ProgramDetails::findOrFail($request->input('id'));
        $fields = ['user_id', 'program_id', 'start_date', 'weeks', 'program_timeline', 'user_timeline', 'completion_status'];

        if ($actor->user_type === 'member') {
            // Workout Progress Submit: members may only report progress on their own enrollment.
            abort_unless((int) $programDetails->user_id === $actor->id, 403, 'You can only submit your own progress.');
            $progress = ['user_timeline', 'completion_status'];
            abort_if($request->hasAny(array_values(array_diff($fields, $progress))), 403, 'Members can only submit progress.');
            $fields = $progress;
        } else {
            $this->authorizeProvider($programDetails->user->service_provider_id, self::ENROLL);

            $targetUser = $programDetails->user;
            if ($request->filled('user_id')) {
                $targetUser = User::query()->findOrFail($request->input('user_id'));
                if ($targetUser->belongsToFitTrackAdmin() || $targetUser->isFitTrackUser()) {
                    return response()->json([
                        'message' => 'FitTrack Admin Provider users cannot be enrolled in programs.',
                    ], 422);
                }
                $this->authorizeProvider($targetUser->service_provider_id, self::ENROLL);
            }
            if ($request->filled('program_id')) {
                $this->rejectForeignProgram((int) $request->input('program_id'), $targetUser);
            }
        }

        $programDetails->update($request->only($fields));
        $programDetails->unsetRelation('user');

        return response()->json([
            'data' => $programDetails,
            'message' => 'Program details updated successfully.',
        ]);
    }

    private function rejectForeignProgram(int $programId, User $member): void
    {
        abort_if(
            (int) Program::findOrFail($programId)->service_provider_id !== (int) $member->service_provider_id,
            422,
            'The program belongs to a different provider.'
        );
    }
}
