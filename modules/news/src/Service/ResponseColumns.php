<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Api\ReceivableStanding;
use Modules\News\Repository\FormField;
use Modules\News\Repository\FormResponse;
use Modules\News\Repository\NewsForm;

/**
 * **One definition of a form's response columns**, consumed by the XLSX
 * export and by the mail-merge variables (ARCHITECTURE.md §8.71quater).
 *
 * There used to be two. `FormController::responseColumns()` built the
 * merge variables and claimed in its own docblock that the two surfaces
 * « cannot describe the same form differently » — which had already
 * stopped being true: the export carried « Montant attendu », « Montant
 * reçu », « Communication structurée » and « Statut paiement », and the
 * variables did not.
 *
 * The argument for leaving them out — *accounting figures, not something
 * to insert in a mail to the respondent* — was too broad. It holds for a
 * chief writing « rendez-vous samedi à 18h ». It does not hold for a
 * payment reminder, where the amount still owed **is** the message. So
 * every column is now a variable like any other, and there is one list to
 * add the next one to.
 *
 * Every value is French and readable by a family: a switch answers
 * « Oui »/« Non », a payment status « Payé »/« Partiel »/« Non payé »,
 * an amount « 45,00 € ». Nothing here can render an internal code.
 */
class ResponseColumns
{
    /** The first column, and the mail merge's address column. */
    public const CONTACT = 'Contact';
    public const AMOUNT_DUE = 'Montant attendu';
    public const AMOUNT_RECEIVED = 'Montant reçu';
    public const STRUCTURED_COMMUNICATION = 'Communication structurée';
    public const PAYMENT_STATUS = 'Statut paiement';
    public const AMOUNT_REMAINING = 'Reste à payer';
    public const BENEFICIARY = 'Bénéficiaire';
    public const IBAN = 'IBAN';
    public const PAYMENT_QR = 'QR de paiement';
    public const PAYMENT_LINK = 'Lien de paiement';
    public const TICKET_REFERENCE = 'Référence du billet';
    public const TICKET_STATE = 'État du billet';
    public const TICKET_USED_AT = "Heure d'entrée";
    public const TICKET_QR = 'QR du billet';

    /**
     * Each receivable's standing, read once per receivable for as long as
     * this reader lives — one export, one draft. Four columns read it,
     * and each reading brings the matching up to date.
     *
     * @var array<int, ?ReceivableStanding>
     */
    private array $standings = [];

    /**
     * @var array<
     *     int,
     *     array{id: int, name: string, label: string, iban: ?string, holder_name: ?string, section_id: ?int}
     * >|null
     */
    private ?array $accounts = null;

    public function __construct(
        private ?ExpectedReceivableInterface $expectedReceivable = null,
        private ?TicketQrTokenService $ticketQrTokens = null,
        private string $baseUrl = '',
        private ?FinanceAccountInterface $financeAccount = null
    ) {
    }

    /**
     * The ordered columns for one form: the contact address, then every
     * input field in the form's own order, then the payment block when
     * the form expects money, then the ticket block when it delivers one.
     *
     * A non-input field (a title, a paragraph) carries no answer and is
     * skipped by the same `isNonInput()` rule both surfaces used before.
     *
     * @param FormField[] $fields
     * @return list<ResponseColumn>
     */
    public function forForm(array $fields, NewsForm $form): array
    {
        $columns = [new ResponseColumn(self::CONTACT, 'contact')];

        foreach ($fields as $field) {
            if ($field->isNonInput()) {
                continue;
            }
            $columns[] = new ResponseColumn(
                (string) $field->label,
                'field',
                $field->id,
                ResponseColumn::KIND_TEXT,
                $field->fieldType
            );
        }

        if ($this->hasPayment($fields)) {
            $columns[] = new ResponseColumn(self::AMOUNT_DUE, 'amount_due', null, ResponseColumn::KIND_AMOUNT_DUE);
            $columns[] = new ResponseColumn(
                self::AMOUNT_RECEIVED,
                'amount_received',
                null,
                ResponseColumn::KIND_AMOUNT_RECEIVED
            );
            $columns[] = new ResponseColumn(self::STRUCTURED_COMMUNICATION, 'structured_communication');
            $columns[] = new ResponseColumn(self::PAYMENT_STATUS, 'payment_status');
            // What a payment reminder needs (issue #1630): what is still
            // owed — not the original amount, for somebody who paid half —
            // who to pay and where, and the QR. The QR is an absolute
            // address for the same reason as the ticket's below, drawn
            // when the mail is opened for what is owed then.
            $columns[] = new ResponseColumn(self::AMOUNT_REMAINING, 'amount_remaining');
            $columns[] = new ResponseColumn(self::BENEFICIARY, 'beneficiary');
            $columns[] = new ResponseColumn(self::IBAN, 'iban');
            $columns[] = new ResponseColumn(self::PAYMENT_QR, 'payment_qr');
            // The page with the QR, what a payment e-mail now links to
            // instead of carrying the image (issue #1765). The QR column
            // stays: a draft a unit saved before still points at it.
            $columns[] = new ResponseColumn(self::PAYMENT_LINK, 'payment_link');
        }

        if ($form->issuesTicket) {
            $columns[] = new ResponseColumn(self::TICKET_REFERENCE, 'ticket_reference');
            $columns[] = new ResponseColumn(self::TICKET_STATE, 'ticket_state');
            $columns[] = new ResponseColumn(self::TICKET_USED_AT, 'ticket_used_at');
            // The QR travels as an absolute URL, which is what a mail
            // client fetches and what a re-imported export hands straight
            // back to the composer (§24.4). It is the one column whose
            // reason to exist is the message rather than the spreadsheet,
            // and it is in both for exactly that reason: an export that
            // could not be re-imported as-is would break the rule the
            // exports are written to.
            $columns[] = new ResponseColumn(self::TICKET_QR, 'ticket_qr');
        }

        return $columns;
    }

    /**
     * A form expects money when it prices at least one field AND the
     * finance module is there to have recorded a receivable. Without the
     * module there is nothing to report and the block simply does not
     * exist — on either surface.
     *
     * @param FormField[] $fields
     */
    public function hasPayment(array $fields): bool
    {
        return $this->expectedReceivable !== null
            && array_filter($fields, static fn(FormField $f): bool => $f->isPriced()) !== [];
    }

    /**
     * One column's value for one response, as text.
     *
     * @param array<int, string> $answers the response's answers, by field id
     */
    public function valueFor(ResponseColumn $column, FormResponse $response, array $answers): string
    {
        $payment = $this->paymentOf($response);

        return match ($column->source) {
            'contact' => $response->contactEmail,
            'field' => $this->fieldValue($column, $answers),
            'amount_due' => $payment !== null ? self::money($payment['amount_due']) : '',
            'amount_received' => self::money($payment['amount_received'] ?? 0),
            'structured_communication' => (string) ($response->structuredCommunication ?? ''),
            'payment_status' => self::statusLabel($payment['status'] ?? null),
            'amount_remaining' => $this->remainingText($response),
            'beneficiary' => $this->accountOf($response)['beneficiary'] ?? '',
            'iban' => $this->accountOf($response)['iban'] ?? '',
            'payment_qr' => $this->paymentQrUrl($response),
            'payment_link' => $this->paymentPageUrl($response),
            'ticket_reference' => $response->hasTicket()
                ? TicketService::format((string) $response->ticketReference)
                : '',
            'ticket_state' => $response->isTicketUsed() ? 'Entré' : 'Non venu',
            'ticket_used_at' => (string) ($response->ticketUsedAt ?? ''),
            'ticket_qr' => $this->ticketQrUrl($response),
            default => '',
        };
    }

    /**
     * The receivable's figures for the export's two numeric cells, in
     * cents — null when the form expects no payment or this response
     * carries no receivable.
     *
     * @return array{amount_due: int, amount_received: int, status: string}|null
     */
    public function paymentOf(FormResponse $response): ?array
    {
        if ($response->receivableId === null || $this->expectedReceivable === null) {
            return null;
        }

        return $this->expectedReceivable->getReceivableStatus($response->receivableId);
    }

    /**
     * Where this response's receivable stands — refunds included, which
     * the plain status does not net — or null without one.
     */
    public function standingOf(FormResponse $response): ?ReceivableStanding
    {
        if ($response->receivableId === null || $this->expectedReceivable === null) {
            return null;
        }
        if (!array_key_exists($response->receivableId, $this->standings)) {
            $this->standings[$response->receivableId] = $this->expectedReceivable->getReceivableStanding(
                ResponseService::RECEIVABLE_SOURCE,
                $response->receivableId
            );
        }

        return $this->standings[$response->receivableId];
    }

    /**
     * The label a family reads for a payment state. Never a status code:
     * this column now travels in a mail to the respondent, and « partial »
     * would be an English internal word landing in a French sentence.
     */
    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            'paid' => 'Payé',
            'partial' => 'Partiel',
            default => 'Non payé',
        };
    }

    /**
     * Cents as the site writes an amount everywhere else — the PHP twin
     * of Twig's `|money_cents`.
     */
    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }

    /**
     * A total of counted things as the site writes a number: « 12 »,
     * « 1 250 », « 2,5 » — no trailing zeros (issue #2247).
     */
    public static function quantity(float $total): string
    {
        return rtrim(rtrim(number_format($total, 6, ',', ' '), '0'), ',');
    }

    /**
     * @param array<int, string> $answers
     */
    private function fieldValue(ResponseColumn $column, array $answers): string
    {
        if ($column->fieldId === null) {
            return '';
        }

        $value = (string) ($answers[$column->fieldId] ?? '');

        return $column->fieldType === FormField::TYPE_SWITCH
            ? ($value === '1' ? 'Oui' : 'Non')
            : $value;
    }

    /**
     * What is still owed, as a family reads an amount; empty without a
     * receivable finance can answer for.
     */
    private function remainingText(FormResponse $response): string
    {
        $standing = $this->standingOf($response);

        return $standing !== null ? self::money($standing->amountRemainingCents) : '';
    }

    /**
     * The beneficiary and the IBAN of the account this response's
     * receivable is paid to — the receivable's own account, the one its
     * QR pays, not whatever the form names today. Empty when there is no
     * receivable, or its account is no longer an active one.
     *
     * @return array{beneficiary: string, iban: string}|null
     */
    private function accountOf(FormResponse $response): ?array
    {
        $accountId = $this->standingOf($response)?->accountId;
        if ($accountId === null || $this->financeAccount === null) {
            return null;
        }

        if ($this->accounts === null) {
            $this->accounts = [];
            foreach ($this->financeAccount->getConfiguredAccounts() as $account) {
                $this->accounts[$account['id']] = $account;
            }
        }

        $account = $this->accounts[$accountId] ?? null;
        if ($account === null) {
            return null;
        }

        return [
            'beneficiary' => (string) ($account['holder_name'] ?? $account['name']),
            'iban' => self::ibanForReading((string) $account['iban']),
        ];
    }

    /**
     * An IBAN in groups of four, the way it is read aloud and typed into
     * a banking app. Only ever displayed: the QR carries its own copy.
     */
    private static function ibanForReading(string $iban): string
    {
        $compact = strtoupper((string) preg_replace('/\s+/', '', $iban));

        return $compact === '' ? '' : trim(chunk_split($compact, 4, ' '));
    }

    /**
     * The payment QR's absolute address while something is still owed,
     * and empty otherwise: a paid response gets no image that would only
     * answer 404 (issue #1630).
     */
    private function paymentQrUrl(FormResponse $response): string
    {
        $standing = $this->standingOf($response);
        if ($standing === null || $standing->amountRemainingCents <= 0 || $this->expectedReceivable === null) {
            return '';
        }

        return (string) $this->expectedReceivable->paymentQrUrl(
            ResponseService::RECEIVABLE_SOURCE,
            (int) $response->receivableId,
            $this->baseUrl
        );
    }

    /**
     * The payment page's absolute address whenever the response carries a
     * receivable (issue #1765). Unlike the QR it stays once paid: the page
     * then says « Paiement reçu — merci », which is the answer a parent
     * opening an old reminder needs.
     */
    private function paymentPageUrl(FormResponse $response): string
    {
        if ($response->receivableId === null || $this->expectedReceivable === null) {
            return '';
        }

        return (string) $this->expectedReceivable->paymentPageUrl(
            ResponseService::RECEIVABLE_SOURCE,
            $response->receivableId,
            $this->baseUrl
        );
    }

    private function ticketQrUrl(FormResponse $response): string
    {
        if (!$response->hasTicket()) {
            return '';
        }

        // An absolute URL rather than an inline image: a mail-merge body
        // is sanitized, and the sanitizer refuses `data:`. Same mechanism
        // as finance's payment reminder.
        return (string) ($this->ticketQrTokens?->urlFor((string) $response->ticketReference, $this->baseUrl) ?? '');
    }
}
