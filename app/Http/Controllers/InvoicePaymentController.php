<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInvoicePaymentRequest;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InvoicePaymentController extends Controller
{
    /**
     * Store a newly created payment
     */
    public function store(StoreInvoicePaymentRequest $request, Invoice $invoice)
    {
        $this->authorize('recordPayment', $invoice);
        if ($invoice->status === 'cancelled') {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Cannot add payment to a cancelled invoice.'], 422);
            }

            return back()->with('error', 'Cannot add payment to a cancelled invoice.');
        }

        if ($invoice->status === 'paid') {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Cannot add payment to an already paid invoice.'], 422);
            }

            return back()->with('error', 'Cannot add payment to an already paid invoice.');
        }

        $data = $request->validated();
        
        // Check for overpayment
        $remainingAmount = $invoice->getRemainingAmount();
        if ($data['amount'] > $remainingAmount) {
            $message = 'Payment amount (' . number_format($data['amount'], 2) . ') exceeds remaining amount (' . number_format($remainingAmount, 2) . ').';

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => ['amount' => [$message]],
                ], 422);
            }

            return back()->withInput()
                ->with('error', $message);
        }

        DB::beginTransaction();
        try {
            $payment = InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'amount' => $data['amount'],
                'payment_date' => $data['payment_date'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            // Update invoice status based on payments (with lock to prevent race condition)
            $invoice->refresh();
            $invoice->updateStatus();

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment recorded successfully.',
                    'data' => [
                        'payment' => [
                            'id' => $payment->id,
                            'amount' => (float) $payment->amount,
                            'payment_date' => optional($payment->payment_date)->toDateString(),
                            'payment_method' => $payment->payment_method,
                            'reference_number' => $payment->reference_number,
                            'notes' => $payment->notes,
                        ],
                        'status' => $invoice->fresh()->status,
                    ],
                ]);
            }

            return back()->with('success', 'Payment recorded successfully.');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to record payment: ' . $e->getMessage(),
                ], 500);
            }

            return back()->withInput()
                ->with('error', 'Failed to record payment: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified payment
     */
    public function destroy(Request $request, InvoicePayment $payment)
    {
        $this->authorize('deletePayment', $payment);
        $invoice = $payment->invoice;

        try {
            $payment->delete();
            
            // Update invoice status after payment deletion
            $invoice->updateStatus();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment deleted successfully.',
                    'data' => ['status' => $invoice->fresh()->status],
                ]);
            }

            return back()->with('success', 'Payment deleted successfully.');
        } catch (\Exception $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete payment: ' . $e->getMessage(),
                ], 500);
            }

            return back()->with('error', 'Failed to delete payment: ' . $e->getMessage());
        }
    }
}
