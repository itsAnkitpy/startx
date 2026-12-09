<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One document as it was issued on a case: where its PDF is, the PDF's SHA-256, and the
 * recipient's answer once given.
 *
 * The PDF is the record, and the database refuses to change what this row says about it or
 * to remove the row. Only the answer is written later, once. A wording edited next year never touches a letter already given,
 * because nothing draws an issued letter again.
 *
 * No factory: the only way a row should come to exist is a letter being drawn and stored, or
 * payroll's certificate uploaded.
 */
#[Fillable(['case_id', 'kind', 'disk', 'path', 'sha256', 'issued_by'])]
class IssuedDocument extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const RelievingLetter = 'relieving_letter';

    public const ExperienceLetter = 'experience_letter';

    /** Drawn by our own page from the exit's settlement lines, never from a client's wording. */
    public const SettlementStatement = 'settlement_statement';

    /**
     * Payroll's certificate, uploaded onto a closed exit and kept byte for byte (step 5, P15):
     * only the official channel can produce it (finding 21), so it is never drawn here.
     */
    public const TaxCertificate = 'tax_certificate';

    /**
     * A candidate's offer (module 10 step 3, P7), drawn from the company's wording. Answered
     * through the onboarding's own step and its link (P6), never through the documents link.
     */
    public const OfferLetter = 'offer_letter';

    /**
     * A new employee's appointment letter (module 10 step 4, P7), drawn from the company's
     * wording after the offer is accepted, and answered "Received" through the documents link.
     */
    public const AppointmentLetter = 'appointment_letter';

    /**
     * What a new employee was assigned when their account was created (module 10 step 6, P14):
     * our own page, as the settlement statement is, answered "Received" through the documents link.
     */
    public const EquipmentReceipt = 'equipment_receipt';

    /** Each answer the recipient may give, as their button reads and as the answer reads after. */
    public const Answers = [
        'received' => ['Received', 'Received'],
        'accepted' => ['Accept', 'Accepted'],
        'refused' => ['Refuse', 'Refused'],
        'declined' => ['Decline', 'Declined'],
    ];

    /**
     * Each kind as a person reads it, the question the exit's page asks before showing it
     * (P7), and the answers its recipient may give (P9): a letter opens for whoever may see
     * the person and is only received; the statement opens only for whoever may see the
     * money on it, and is accepted or refused; the tax certificate opens only for whoever may
     * also read tax numbers (P17), and is only received. The offer carries the candidate's pay,
     * so it opens only for whoever started the onboarding or may see the money over its
     * department, and is answered on its own step, so the documents link offers no answer to it.
     * The appointment letter carries the same pay, so it opens by the offer's rule (Ankit,
     * 7 December 2026), and is only received. The Equipment receipt carries no pay, so it opens
     * as a letter does, and is only received.
     */
    private const Kinds = [
        self::RelievingLetter => ['Relieving letter', 'view', ['received']],
        self::ExperienceLetter => ['Experience letter', 'view', ['received']],
        self::SettlementStatement => ['Settlement statement', 'viewSettlement', ['accepted', 'refused']],
        self::TaxCertificate => ['Yearly salary tax certificate', 'viewTaxCertificate', ['received']],
        self::OfferLetter => ['Offer letter', 'viewOffer', []],
        self::AppointmentLetter => ['Appointment letter', 'viewOffer', ['received']],
        self::EquipmentReceipt => ['Equipment receipt', 'view', ['received']],
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'answered_at' => 'datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ProcessCase::class, 'case_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public static function nameOf(string $kind): string
    {
        return self::Kinds[$kind][0];
    }

    public function name(): string
    {
        return self::nameOf($this->kind);
    }

    /** The case policy's question that opens a document of this kind. */
    public static function openedByOf(string $kind): string
    {
        return self::Kinds[$kind][1];
    }

    public function openedBy(): string
    {
        return self::openedByOf($this->kind);
    }

    /**
     * The answers its recipient may give.
     *
     * @return list<string>
     */
    public function answersOffered(): array
    {
        return self::Kinds[$this->kind][2];
    }

    /**
     * Whether a kind is answered through the documents link, rather than not at all or on a
     * step of its own as the offer is.
     */
    public static function answeredThroughTheirLink(string $kind): bool
    {
        return self::Kinds[$kind][2] !== [];
    }

    /**
     * The kinds the documents link lists and answers: every one but the offer.
     *
     * @return list<string>
     */
    public static function kindsAnsweredThroughTheirLink(): array
    {
        return array_values(array_filter(array_keys(self::Kinds), self::answeredThroughTheirLink(...)));
    }

    /** Whether it still waits for an answer through the documents link. */
    public function waitsOnTheirLink(): bool
    {
        return $this->answer === null && self::answeredThroughTheirLink($this->kind);
    }

    /** Where it stands, as a person reads it: "Received on 27 November 2026", or nothing yet. */
    public function answerReads(string $timezone): ?string
    {
        return $this->answer === null
            ? null
            : self::Answers[$this->answer][1].' on '.$this->answered_at->timezone($timezone)->format('j F Y');
    }
}
