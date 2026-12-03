<?php

namespace App\Http;

use App\Instance\Settings;
use App\Mail\PlaneSmtp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class InstanceConfigurationController
{
    public function list(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $rows = DB::table('instance_configurations')->whereNull('deleted_at')->latest('created_at')->get();
        return response()->json($rows->map(self::resource(...)), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $changes = $request->all();
        return DB::transaction(function () use ($changes): JsonResponse {
            $rows = DB::table('instance_configurations')->whereNull('deleted_at')
                ->whereIn('key', array_keys($changes))->latest('created_at')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $input = $changes[$row->key];
                abort_if(is_array($input) || is_object($input), 400);
                $value = trim((string) $input);
                $row->value = $row->is_encrypted && $value !== '' ? Settings::encrypt($value) : $value;
                DB::table('instance_configurations')->where('id', $row->id)->update(['value' => $row->value]);
            }
            return response()->json($rows->map(self::resource(...)), headers: ['Cache-Control' => 'private, no-store']);
        });
    }

    public function disableEmail(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        DB::transaction(static function (): void {
            $query = DB::table('instance_configurations')->whereNull('deleted_at');
            (clone $query)->whereIn('key', ['EMAIL_HOST', 'EMAIL_HOST_USER', 'EMAIL_HOST_PASSWORD', 'EMAIL_PORT', 'EMAIL_FROM'])->update(['value' => '']);
            $query->where('key', 'ENABLE_SMTP')->update(['value' => '0']);
        });
        return response()->json(null);
    }

    public function testEmail(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $recipient = $request->input('receiver_email');
        if (!is_string($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error' => 'Receiver email is required'], 400);
        }
        try {
            PlaneSmtp::sendTest($recipient);
        } catch (\RuntimeException|TransportExceptionInterface|\InvalidArgumentException) {
            return response()->json(['error' => 'Could not send the test email.'], 400);
        }
        return response()->json(['message' => 'Email successfully sent.']);
    }

    private static function resource(object $row): array
    {
        $data = (array) $row;
        if ($row->is_encrypted && $row->value !== '' && $row->value !== null) {
            $data['value'] = Settings::decrypt($row->value);
        }
        $data['created_by'] = $row->created_by_id;
        $data['updated_by'] = $row->updated_by_id;
        unset($data['created_by_id'], $data['updated_by_id']);
        return $data;
    }
}
