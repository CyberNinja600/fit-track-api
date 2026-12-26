<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Models\ProgramDetails;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrainerController extends Controller
{
    private const ASSIGN_PROGRAM = [Role::ROLE_TRAINER, Role::ROLE_ASSIGN_PROGRAM];

    private const ASSIGN_SUB_TRAINER = [Role::ROLE_TRAINER, Role::ROLE_ASSIGN_SUB_TRAINER];

    public function index(Request $request): JsonResponse
    {
        $spId = $this->listingProviderId($request->input('service_provider_id'), [
            Role::ROLE_MEMBER_ADMIN, Role::ROLE_ASSIGN_TRAINER, ...self::ASSIGN_PROGRAM, ...self::ASSIGN_SUB_TRAINER,
        ]);

        $trainers = User::query()
            ->where('user_type', 'staff')
            ->when($spId, fn ($q) => $q->where('service_provider_id', $spId))
            ->whereHas('roles', fn ($q) => $q->where('role_name', Role::ROLE_TRAINER))
            ->get(['id', 'name', 'service_provider_id']);

        return response()->json(['data' => $trainers]);
    }

    public function assignProgram(Request $request): JsonResponse
    {
        abort_if($this->actor()->isFitTrackUser(), 403, 'Programs cannot be assigned under the FitTrack Admin Provider.');

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:users,id'],
            'program_id' => ['required', 'integer', 'exists:programs,id'],
            'start_date' => ['nullable', 'date'],
            'weeks' => ['nullable', 'integer', 'between:0,15'],
        ]);

        $member = User::query()->findOrFail($validated['member_id']);
        abort_if($member->user_type !== 'member', 422, 'Programs can only be assigned to members.');
        $this->authorizeProvider($member->service_provider_id, self::ASSIGN_PROGRAM);

        $program = Program::findOrFail($validated['program_id']);
        abort_if(
            (int) $program->service_provider_id !== (int) $member->service_provider_id,
            422,
            'The program belongs to a different provider.'
        );

        $enrollment = ProgramDetails::firstOrCreate(
            ['user_id' => $member->id, 'program_id' => $program->id],
            ['start_date' => $validated['start_date'] ?? null, 'weeks' => $validated['weeks'] ?? null]
        );

        return response()->json(['message' => 'Program assigned to member.', 'data' => $enrollment]);
    }

    public function assignSubTrainer(Request $request): JsonResponse
    {
        abort_if($this->actor()->isFitTrackUser(), 403, 'Trainers cannot be assigned under the FitTrack Admin Provider.');

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:users,id'],
            'sub_trainer_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $member = User::query()->findOrFail($validated['member_id']);
        abort_if($member->user_type !== 'member', 422, 'Sub-trainers can only be assigned to members.');
        $this->authorizeProvider($member->service_provider_id, self::ASSIGN_SUB_TRAINER);

        $subTrainer = User::query()->findOrFail($validated['sub_trainer_id']);
        abort_if(
            $subTrainer->user_type !== 'staff'
                || (int) $subTrainer->service_provider_id !== (int) $member->service_provider_id
                || ! $subTrainer->hasRole(Role::ROLE_TRAINER),
            422,
            'The sub-trainer must be a staff member of the same provider with the Trainer role.'
        );
        abort_if(
            $member->trainers()->wherePivot('is_primary', true)->whereKey($subTrainer->id)->exists(),
            422,
            'This trainer is already the primary trainer.'
        );

        $member->trainers()->syncWithoutDetaching([$subTrainer->id => ['is_primary' => false]]);

        return response()->json(['message' => 'Sub-trainer assigned.']);
    }
}
