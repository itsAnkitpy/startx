<?php

namespace App\Http\Controllers;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Process\StepLink;
use Illuminate\Http\Response;

/**
 * Two of the three things somebody with no account can do: look at the step they were
 * sent, and ask for a new link when the one they have has stopped working. Answering it is
 * {@see AnswerThroughALink}, the form on the page this draws.
 *
 * There is no account and no queue behind any of it. The token in the address is the
 * entire permission and every one of the three checks it again on the server — this class
 * holds no rule of its own, it only chooses which page to draw.
 *
 * A refusal that means the link is finished is drawn on the same page a wrong company
 * address is drawn on, in the same words the engine wrote, and carries the one way forward
 * there is: ask for another link, sent to the address already on the record. A refusal
 * over what was typed is a different thing and stays on the form, because the link is fine
 * and there is something to correct.
 */
class StepLinkController extends Controller
{
    /** The step, and the answers it allows. Opening it costs one of the link's opens. */
    public function show(string $token, StepLink $links): Response
    {
        $link = $links->find($token);

        if ($link === null) {
            return $this->refused(ProcessRefused::thatLinkNoLongerOpens()->getMessage());
        }

        try {
            $waiting = $links->stepItAnswers($link, toOpenThePage: true);
        } catch (ProcessRefused $refused) {
            return $this->refused($refused->getMessage(), $token);
        }

        $links->opened($link);

        return response()->view('step-link', [
            'token' => $token,
            'case' => $waiting->case,
            'step' => $waiting->step,
        ]);
    }

    /**
     * Send another link for the same step, to the address it was sent to before.
     *
     * The address is never read from this request. Somebody holding a dead link may ask
     * for a live one and that is the whole of it — choosing where the next one goes would
     * turn a finished link into a way of having it delivered somewhere else. For the same
     * reason the page that follows does not name the address back: whoever pressed the
     * button is not necessarily the person it belongs to.
     */
    public function again(string $token, StepLink $links): Response
    {
        $link = $links->find($token);

        if ($link === null) {
            return $this->refused(ProcessRefused::thatLinkNoLongerOpens()->getMessage());
        }

        try {
            $links->issueAgain($link);
        } catch (ProcessRefused $refused) {
            return $this->refused($refused->getMessage());
        }

        return $this->door(
            'A new link is on its way',
            'It has gone to the same address as the last one, and works for the next '
                .StepLink::LastsHours.' hours.',
        );
    }

    /** A refusal, with the offer of a new link where there is a link to re-issue. */
    private function refused(string $message, ?string $askAgainFor = null): Response
    {
        return $this->door('This link no longer opens', $message, $askAgainFor, 403);
    }

    private function door(string $heading, string $message, ?string $askAgainFor = null, int $status = 200): Response
    {
        return response()->view('tenant-door', array_filter([
            'heading' => $heading,
            'message' => $message,
            'askAgainFor' => $askAgainFor,
        ]), $status);
    }
}
