<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserCollection;
use App\Http\Resources\User\UserResource;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\User\Http\Requests\User\ResetTeamMemberPasswordRequest;
use Modules\User\Http\Requests\User\StoreTeamMemberRequest;
use Modules\User\Http\Requests\User\UpdateTeamMemberRequest;
use Throwable;

class TeamMemberController extends Controller
{
    public function __construct(
        protected ActivityService $activityService,
        protected UserNotificationService $notifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $owner = $request->user();
        if (! $owner instanceof User || ! $owner->canManageTeam()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền quản lý nhân viên.',
                'result' => [],
            ], 403);
        }

        $members = $owner->teamMembers()
            ->with(['wallet', 'roles'])
            ->orderByDesc('id')
            ->get();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', UserCollection::collection($members));
    }

    public function store(StoreTeamMemberRequest $request): JsonResponse
    {
        $owner = $request->user();
        if (! $owner instanceof User || ! $owner->canManageTeam()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền quản lý nhân viên.',
                'result' => [],
            ], 403);
        }

        DB::beginTransaction();

        try {
            $teamMember = User::create([
                'parent_user_id' => $owner->id,
                'name' => $request->input('name'),
                'username' => $request->input('username'),
                'email' => $request->input('email'),
                'phone' => $request->input('phone'),
                'password' => Hash::make($request->input('password')),
                'affiliate_code' => Str::random(20),
                'status' => $request->input('status', User::ACTIVE),
                'is_staff' => User::IS_USER,
                'email_verified_at' => now(),
                'description' => 'Tạo bởi tài khoản chủ',
            ]);

            $this->activityService->log([
                'user_id' => $owner->id,
                'action' => 'Team member: Create',
                'action_type' => 'create',
                'metadata' => [
                    'team_member_id' => $teamMember->id,
                    'team_member_email' => $teamMember->email,
                ],
            ]);

            DB::commit();

            $teamMember->load(['wallet', 'roles']);

            return $this->apiResponse(true, 'Tạo thành viên thành công', new UserResource($teamMember));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo thành viên thất bại: '.$exception->getMessage());
        }
    }

    public function update(UpdateTeamMemberRequest $request, int $id): JsonResponse
    {
        $owner = $request->user();
        if (! $owner instanceof User || ! $owner->canManageTeam()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền quản lý nhân viên.',
                'result' => [],
            ], 403);
        }

        $teamMember = $owner->teamMembers()->whereKey($id)->first();
        if (! $teamMember) {
            return response()->json([
                'status' => false,
                'message' => 'Không tìm thấy tài khoản nhân viên.',
                'result' => [],
            ], 404);
        }

        DB::beginTransaction();

        try {
            $teamMember->update($request->validated());

            $this->activityService->log([
                'user_id' => $owner->id,
                'action' => 'Team member: Update',
                'action_type' => 'update',
                'metadata' => [
                    'team_member_id' => $teamMember->id,
                    'fields' => array_keys($request->validated()),
                ],
            ]);

            DB::commit();

            $teamMember->load(['wallet', 'roles']);

            return $this->apiResponse(true, 'Cập nhật thành viên thành công', new UserResource($teamMember));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thành viên thất bại: '.$exception->getMessage());
        }
    }

    public function resetPassword(ResetTeamMemberPasswordRequest $request, int $id): JsonResponse
    {
        $owner = $request->user();
        if (! $owner instanceof User || ! $owner->canManageTeam()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền quản lý nhân viên.',
                'result' => [],
            ], 403);
        }

        $teamMember = $owner->teamMembers()->whereKey($id)->first();
        if (! $teamMember) {
            return response()->json([
                'status' => false,
                'message' => 'Không tìm thấy tài khoản nhân viên.',
                'result' => [],
            ], 404);
        }

        $teamMember->password = Hash::make($request->input('password'));
        $teamMember->save();

        $this->activityService->log([
            'user_id' => $owner->id,
            'action' => 'Team member: Reset password',
            'action_type' => 'update',
            'metadata' => [
                'team_member_id' => $teamMember->id,
            ],
        ]);

        $this->notifications->passwordChanged($teamMember);

        return $this->apiResponse(true, 'Đặt lại mật khẩu thành viên thành công');
    }
}
