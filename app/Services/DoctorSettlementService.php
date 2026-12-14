<?php

namespace App\Services;

use App\Data\BookingPaymentRow;
use App\Models\Doctor;
use App\Models\DoctorSettlement;
use App\Models\DoctorSettlementLine;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DoctorSettlementService
{
    public function __construct(
        private readonly BookingPaymentsService $bookingPayments
    ) {}

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function periodBounds(string $periodType, Carbon $referenceDate): array
    {
        $ref = $referenceDate->copy()->startOfDay();

        if ($periodType === DoctorSettlement::PERIOD_MONTHLY) {
            return [$ref->copy()->startOfMonth(), $ref->copy()->endOfMonth()];
        }

        return [$ref->copy()->startOfWeek(), $ref->copy()->endOfWeek()];
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{billing_id: int|null, description: string, amount: float}>
     */
    public function collectLineDataForPeriod(Doctor $doctor, Carbon $periodStart, Carbon $periodEnd)
    {
        $payments = $this->bookingPayments
            ->completedPaymentsForDoctorInPeriod($doctor, $periodStart, $periodEnd)
            ->with([
                'invoice.billing',
                'invoice.appointment',
                'invoice.pendingBookings',
                'invoice.pendingClinicBookings',
                'invoice.doctorBookingDiscountCode',
                'invoice.clinicBookingDiscountCode',
            ])
            ->orderBy('payment_date')
            ->get();

        return $payments->map(function (Payment $payment) {
            $billing = $payment->invoice?->billing;
            $billPart = $billing?->bill_number
                ? 'Bill '.$billing->bill_number
                : ($billing ? 'Billing #'.$billing->id : 'Invoice #'.($payment->invoice_id ?? '—'));
            $source = $this->bookingPayments->labelForPayment($payment);

            return [
                'billing_id' => $billing?->id,
                'description' => $billPart.' — '.$source.' — '.($payment->payment_date?->format('Y-m-d') ?? ''),
                'amount' => (float) $payment->amount,
            ];
        });
    }

    public function createDraftSettlement(
        Doctor $doctor,
        string $periodType,
        Carbon $referenceDate,
        ?string $notes = null
    ): DoctorSettlement {
        [$start, $end] = $this->periodBounds($periodType, $referenceDate);

        return $this->createDraftSettlementForDateRange($doctor, $start, $end, $periodType, $notes);
    }

    public function createDraftSettlementForDateRange(
        Doctor $doctor,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $periodType = DoctorSettlement::PERIOD_CUSTOM,
        ?string $notes = null,
        string $initialStatus = DoctorSettlement::STATUS_DRAFT
    ): DoctorSettlement {
        $start = $periodStart->copy()->startOfDay();
        $end = $periodEnd->copy()->startOfDay();

        if ($end->lt($start)) {
            throw new \InvalidArgumentException('Period end must be on or after period start.');
        }

        if (! in_array($initialStatus, [
            DoctorSettlement::STATUS_DRAFT,
            DoctorSettlement::STATUS_SUBMITTED,
        ], true)) {
            throw new \InvalidArgumentException('Initial status must be draft or submitted.');
        }

        $existing = DoctorSettlement::query()
            ->where('doctor_id', $doctor->id)
            ->whereDate('period_start', $start->toDateString())
            ->whereDate('period_end', $end->toDateString())
            ->first();

        if ($existing) {
            throw new \InvalidArgumentException('A settlement for this doctor and date range already exists.');
        }

        $lines = $this->collectLineDataForPeriod($doctor, $start, $end);
        $total = round((float) $lines->sum('amount'), 2);

        return DB::transaction(function () use ($doctor, $periodType, $start, $end, $notes, $lines, $total, $initialStatus) {
            $settlement = DoctorSettlement::create([
                'doctor_id' => $doctor->id,
                'period_type' => $periodType,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'status' => $initialStatus,
                'total_amount' => $total,
                'notes' => $notes,
                'submitted_at' => $initialStatus === DoctorSettlement::STATUS_SUBMITTED ? now() : null,
            ]);

            foreach ($lines as $row) {
                DoctorSettlementLine::create([
                    'doctor_settlement_id' => $settlement->id,
                    'billing_id' => $row['billing_id'],
                    'description' => $row['description'],
                    'amount' => $row['amount'],
                ]);
            }

            return $settlement->load('lines');
        });
    }

    public function submitForReview(DoctorSettlement $settlement): DoctorSettlement
    {
        if (! $settlement->isDraft()) {
            throw new \InvalidArgumentException('Only draft settlements can be submitted.');
        }

        $settlement->update([
            'status' => DoctorSettlement::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ]);

        return $settlement->fresh();
    }

    /**
     * Rebuild line items and total from completed payments for this settlement's doctor and period.
     * Use after logic changes or to fix settlements that were saved with incorrect totals.
     */
    public function recalculateLinesFromPayments(DoctorSettlement $settlement): DoctorSettlement
    {
        if (! in_array($settlement->status, [
            DoctorSettlement::STATUS_DRAFT,
            DoctorSettlement::STATUS_SUBMITTED,
        ], true)) {
            throw new \InvalidArgumentException(
                'Only draft or submitted settlements can be recalculated from payments.'
            );
        }

        $doctor = $settlement->doctor()->firstOrFail();
        $periodStart = Carbon::parse($settlement->period_start)->startOfDay();
        $periodEnd = Carbon::parse($settlement->period_end)->startOfDay();

        $lines = $this->collectLineDataForPeriod($doctor, $periodStart, $periodEnd);
        $total = round((float) $lines->sum('amount'), 2);

        return DB::transaction(function () use ($settlement, $lines, $total) {
            $settlement->lines()->delete();

            foreach ($lines as $row) {
                DoctorSettlementLine::create([
                    'doctor_settlement_id' => $settlement->id,
                    'billing_id' => $row['billing_id'],
                    'description' => $row['description'],
                    'amount' => $row['amount'],
                ]);
            }

            $settlement->update(['total_amount' => $total]);

            return $settlement->fresh(['lines.billing']);
        });
    }

    /**
     * Match each settlement line to its underlying booking payment row for export/display.
     *
     * @return Collection<int, array{line: DoctorSettlementLine, row: BookingPaymentRow|null}>
     */
    public function exportEntriesForSettlement(DoctorSettlement $settlement): Collection
    {
        $settlement->loadMissing(['doctor', 'lines']);

        $doctor = $settlement->doctor;
        $periodStart = Carbon::parse($settlement->period_start)->startOfDay();
        $periodEnd = Carbon::parse($settlement->period_end)->startOfDay();

        $payments = $this->bookingPayments
            ->completedPaymentsForDoctorInPeriod($doctor, $periodStart, $periodEnd)
            ->with($this->bookingPayments->bookingPaymentsEagerLoads())
            ->orderBy('payment_date')
            ->get();

        $usedPaymentIds = [];

        return $settlement->lines->map(function (DoctorSettlementLine $line) use ($payments, &$usedPaymentIds) {
            $payment = $this->matchPaymentToLine($line, $payments, $usedPaymentIds);

            if ($payment) {
                $usedPaymentIds[] = $payment->id;
            }

            return [
                'line' => $line,
                'row' => $payment ? BookingPaymentRow::fromPayment($payment) : null,
            ];
        });
    }

    /**
     * @param  array<int, int>  $usedPaymentIds
     */
    private function matchPaymentToLine(DoctorSettlementLine $line, Collection $payments, array $usedPaymentIds): ?Payment
    {
        $candidates = $payments->filter(fn (Payment $payment) => ! in_array($payment->id, $usedPaymentIds, true));

        if ($line->billing_id) {
            $match = $candidates->first(function (Payment $payment) use ($line) {
                $billingId = $payment->invoice?->billing?->id;

                return $billingId
                    && (int) $billingId === (int) $line->billing_id
                    && abs((float) $payment->amount - (float) $line->amount) < 0.01;
            });

            if ($match) {
                return $match;
            }
        }

        $lineDate = $this->paymentDateFromLineDescription($line->description);

        return $candidates->first(function (Payment $payment) use ($line, $lineDate) {
            if (abs((float) $payment->amount - (float) $line->amount) >= 0.01) {
                return false;
            }

            if ($lineDate === null) {
                return true;
            }

            return $payment->payment_date?->format('Y-m-d') === $lineDate;
        });
    }

    private function paymentDateFromLineDescription(string $description): ?string
    {
        if (preg_match('/(\d{4}-\d{2}-\d{2})\s*$/', $description, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
