<?php

namespace App\Http\Controllers;

use App\Exceptions\ProcessRefused;
use App\Models\IntegrationConnection;
use App\Process\CaseEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A company's helpdesk saying a ticket is closed (module 11 step 3), on the company's own
 * address, so the key finds only that company's helpdesk.
 *
 * The key comes as a bearer token, or as the user of a basic sign-in with any password, because
 * Freshservice can send only a user and password. Every answer is a sentence the helpdesk keeps
 * in its own log: 200 for done and for nothing to do, so the helpdesk does not send it again;
 * 401 for a key that finds nothing; 422 for a ticket we cannot act on, with the reason.
 */
class TicketClosedController extends Controller
{
    public function __invoke(Request $request, string $number): JsonResponse
    {
        $helpdesk = IntegrationConnection::calling($request->bearerToken() ?? $request->getUser());

        if ($helpdesk === null) {
            return response()->json(['message' => 'That key opens nothing here. Make a new one on the helpdesk connection in StartX.'], 401);
        }

        try {
            return response()->json(['message' => (new CaseEngine)->decideForAClosedTicket($helpdesk, $number)]);
        } catch (ProcessRefused $refused) {
            return response()->json(['message' => $refused->getMessage()], 422);
        }
    }
}
