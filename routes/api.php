<?php

use App\Http\Controllers\TicketClosedController;
use Illuminate\Support\Facades\Route;

/*
| A company's helpdesk saying one of the tickets a step raised is closed (module 11 step 3). The
| only way in for another tool, and it does one thing.
|
| On the company's own address, so the wall that scopes every query is already in place and a
| key only ever finds its own company's helpdesk and tickets, as a leaver's link does. No session
| and no form token: the key the helpdesk sends is the whole permission. The number goes in the
| address, where every helpdesk can put a placeholder, in the shape a ticket number is kept in.
*/
Route::post('tickets/{number}/closed', TicketClosedController::class)
    ->where('number', '[A-Za-z0-9_-]{1,64}')
    ->middleware('throttle:helpdesk')
    ->name('ticket-closed');
