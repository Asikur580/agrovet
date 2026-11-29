<?php

namespace App\Http\Controllers;

use Exception;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Customer;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\SmsService;
use App\Services\InvoiceDueService;

class PaymentController extends Controller
{
    protected $smsService;

    public function __construct(SmsService $smsService)
    {
        $this->smsService = $smsService;
    }

    public function index(Request $request)
    {
        try {
            $query = Payment::with([
                'customer:id,customer_name,phone,address',
                'employee:id,name,employee_id',
                'supplier:id,proprietor_name,phone',
                'approver:id,name'
            ]);

            if ($request->has('status') && in_array($request->status, ['pending', 'approved', 'rejected'], true)) {
                $query->where('status', $request->status);
            }

            if ($request->has('cust_id')) {
                $query->where('cust_id', $request->cust_id);
            }

            if ($request->has('employee_id')) {
                $query->where('employee_id', $request->employee_id);
            }

            if ($request->from_date && $request->to_date) {
                $query->whereBetween('payment_date', [$request->from_date, $request->to_date]);
            }

            $payments = $query->orderByDesc('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'All payments retrieved successfully',
                'data' => $payments,
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction(); // Begin transaction

            $validatedData = $request->validate([
                'employee_id' => 'nullable|exists:employees,id',
                'cust_id' => 'nullable|exists:customers,id',
                'supplier_id' => 'nullable|exists:suppliers,id',
                'amount' => 'required|numeric|min:0.01',
                'payment_method' => 'required|in:cash,check',
                'payment_date' => 'required|string',
                'note' => 'nullable|string',
                'receipt_image' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:10240',
            ]);

            // Handle receipt image upload
            if ($request->hasFile('receipt_image')) {
                $file = $request->file('receipt_image');
                $fileName = 'receipt_' . time() . '_' . uniqid() . '.' . ($file->getClientOriginalExtension() ?: 'jpg');
                $targetDir = storage_path('app/public/payments');
                if (!file_exists($targetDir)) {
                    mkdir($targetDir, 0755, true);
                }
                $file->move($targetDir, $fileName);
                $validatedData['receipt_image'] = 'payments/' . $fileName;
            }

            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation
                ? $user->employee->designation->slug
                : 'admin';
            $isAdmin = in_array($designation, ['admin', 'super_admin', 'developer'], true);

            // If admin specifies status, respect it. Otherwise, admin auto-approves, officers require approval (pending)
            if ($request->has('status') && in_array($request->status, ['pending', 'approved', 'rejected'], true)) {
                $validatedData['status'] = $isAdmin ? $request->status : 'pending';
            } else {
                $validatedData['status'] = $isAdmin ? 'approved' : 'pending';
            }

            if ($validatedData['status'] === 'approved') {
                $validatedData['approved_by'] = $user?->id;
                $validatedData['approved_at'] = now();
            }

            // Create payment
            $payment = Payment::create($validatedData);

            // Sync FIFO dues for customer invoices if payment is approved
            if (!empty($payment->cust_id) && $payment->status === 'approved') {
                InvoiceDueService::syncCustomerInvoiceDues((int)$payment->cust_id);
            }

            DB::commit(); // Commit transaction

            // Customer SMS notification (only if approved)
            if ($payment->cust_id && $payment->status === 'approved') {
                $customer = Customer::find($payment->cust_id);
                if ($customer && $customer->phone && $customer->sms_enabled) {
                    $custTotalPurchase = Invoice::where('cust_id', $customer->id)->sum('grand_total');
                    $custTotalPayment = Payment::where('cust_id', $customer->id)->where('status', 'approved')->sum('amount');
                    $currentDue = ($customer->old_due + $custTotalPurchase) - $custTotalPayment;

                    $message = "Dear Customer,\n{$customer->customer_name}\nYour payment of {$payment->amount} TK has been successfully received. Your current due: {$currentDue} TK. Thank you. - Radian Agrovet";
                    $this->smsService->sendSms($customer->phone, $message, $customer->id);
                }
            }

            $message = $payment->status === 'approved'
                ? 'Payment created and due adjusted successfully'
                : 'Payment collection submitted successfully and sent for Admin approval';

            return response()->json([
                'status' => true,
                'message' => $message,
                'data' => $payment,
            ]);
        } catch (Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    public function show($id)
    {
        try {
            $payment = Payment::findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Payment retrieved successfully',
                'data' => $payment,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    public function custPaymentHistory($custId)
    {
        try {
            // Validate custId
            if (empty($custId)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer ID is required.',
                    'data' => null,
                ]);
            }

            // Check if customer exists
            $customerExists = Customer::where('id', $custId)->exists();
            if (!$customerExists) {
                return response()->json([
                    'status' => false,
                    'message' => 'Customer not found.',
                    'data' => null,
                ]);
            }

            // Retrieve payment history with customer and employee names
            $custPaymentHistory = Payment::select(
                'payments.id',
                'customers.customer_name as customer_name',
                'employees.name as employee_name',
                'payments.amount',
                'payments.payment_method',
                'payments.payment_date',
                'payments.status',
                'payments.receipt_image',
                'payments.note',
                'payments.rejection_note'
            )
                ->join('customers', 'payments.cust_id', '=', 'customers.id') // Join with customers table
                ->join('employees', 'payments.employee_id', '=', 'employees.id') // Join with employees table
                ->where('payments.cust_id', $custId)
                ->orderBy('payments.payment_date', 'desc')
                ->get();

            // Return success response
            return response()->json([
                'status' => true,
                'message' => 'Customer Payment History retrieved successfully.',
                'data' => $custPaymentHistory,
            ]);
        } catch (Exception $e) {
            // Catch and return error
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    public function supplierPaymentHistory($supplierId)
    {
        try {
            // Validate supplierId
            if (empty($supplierId)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Supplier ID is required.',
                    'data' => null,
                ]);
            }

            // Check if supplier exists (assuming a Supplier model)
            $supplierExists = Supplier::where('id', $supplierId)->exists();
            if (!$supplierExists) {
                return response()->json([
                    'status' => false,
                    'message' => 'Supplier not found.',
                    'data' => null,
                ]);
            }

            // Retrieve supplier payment history with supplier name
            $supplierPaymentHistory = Payment::select(
                'payments.id',
                'suppliers.proprietor_name as supplier_name',
                'payments.amount',
                'payments.payment_method',
                'payments.payment_date'
            )
                ->join('suppliers', 'payments.supplier_id', '=', 'suppliers.id') // Join with suppliers table
                ->where('payments.supplier_id', $supplierId)
                ->orderBy('payments.payment_date', 'desc')
                ->get();

            // Return success response
            return response()->json([
                'status' => true,
                'message' => 'Supplier Payment History retrieved successfully.',
                'data' => $supplierPaymentHistory,
            ]);
        } catch (Exception $e) {
            // Catch and return error
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }


    public function update(Request $request, $id)
    {
        try {
            $validatedData = $request->validate([
                'employee_id' => 'nullable|exists:employees,id',
                'cust_id' => 'nullable|exists:customers,id',
                'supplier_id' => 'nullable|exists:suppliers,id',
                'amount' => 'required|numeric',
                'payment_method' => 'required|in:cash,check',
                'payment_date' => 'required|string',
            ]);

            $payment = Payment::findOrFail($id);
            $previousCustId = $payment->cust_id;
            $payment->update($validatedData);

            // Re-sync invoice dues for previous and current customer
            if ($previousCustId) {
                InvoiceDueService::syncCustomerInvoiceDues((int)$previousCustId);
            }
            if (!empty($payment->cust_id) && (int)$payment->cust_id !== (int)$previousCustId) {
                InvoiceDueService::syncCustomerInvoiceDues((int)$payment->cust_id);
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment updated successfully',
                'data' => $payment,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    public function destroy($id)
    {
        try {
            $payment = Payment::findOrFail($id);
            $custId = $payment->cust_id;
            $payment->delete();

            if ($custId && $payment->status === 'approved') {
                InvoiceDueService::syncCustomerInvoiceDues((int)$custId);
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment deleted successfully',
                'data' => null,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ]);
        }
    }

    /**
     * Retrieve pending payment requests for approval.
     */
    public function pendingPayments(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation
                ? $user->employee->designation->slug
                : 'admin';

            $query = Payment::with([
                'customer:id,customer_name,phone,address,employee_id',
                'employee:id,name,employee_id',
                'supplier:id,proprietor_name,phone'
            ])->where('status', 'pending');

            // Scoping based on designation
            if ($designation === 'officer') {
                $query->where('employee_id', $user->employee->id);
            } elseif ($designation === 'manager') {
                $officerIds = DB::table('relations')->where('relation_id', $user->employee->id)->pluck('employee_id');
                $allEmployeeIds = $officerIds->push($user->employee->id);
                $query->whereIn('employee_id', $allEmployeeIds);
            } elseif ($designation === 'rsm') {
                $managerIds = DB::table('relations')->where('relation_id', $user->employee->id)->pluck('employee_id');
                $officerIds = DB::table('relations')->whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);
                $query->whereIn('employee_id', $allEmployeeIds);
            }

            $pending = $query->orderByDesc('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'Pending payments retrieved successfully',
                'data' => $pending,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ]);
        }
    }

    /**
     * Quick count of pending payment requests for badges.
     */
    public function pendingCount(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation
                ? $user->employee->designation->slug
                : 'admin';

            $query = Payment::where('status', 'pending');

            if ($designation === 'officer') {
                $query->where('employee_id', $user->employee->id);
            } elseif ($designation === 'manager') {
                $officerIds = DB::table('relations')->where('relation_id', $user->employee->id)->pluck('employee_id');
                $allEmployeeIds = $officerIds->push($user->employee->id);
                $query->whereIn('employee_id', $allEmployeeIds);
            } elseif ($designation === 'rsm') {
                $managerIds = DB::table('relations')->where('relation_id', $user->employee->id)->pluck('employee_id');
                $officerIds = DB::table('relations')->whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);
                $query->whereIn('employee_id', $allEmployeeIds);
            }

            $count = $query->count();

            return response()->json([
                'status' => true,
                'count' => $count,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'count' => 0,
            ]);
        }
    }

    /**
     * Approve a pending payment request.
     */
    public function approve(Request $request, $id)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation
                ? $user->employee->designation->slug
                : 'admin';

            $hasApprovePerm = $user && (
                $user->hasPermissionTo('Payment-approve') ||
                $user->hasPermissionTo('Developer')
            );

            if (!$hasApprovePerm && !in_array($designation, ['admin', 'super_admin', 'developer', 'rsm', 'manager'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized to approve payments.',
                ], 403);
            }

            $payment = Payment::findOrFail($id);

            if ($payment->status === 'approved') {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment is already approved.',
                ], 400);
            }

            DB::beginTransaction();

            $payment->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'rejection_note' => null,
            ]);

            // Sync FIFO dues for customer invoices
            if (!empty($payment->cust_id)) {
                InvoiceDueService::syncCustomerInvoiceDues((int)$payment->cust_id);
            }

            DB::commit();

            // Send SMS to customer now that payment is approved
            if ($payment->cust_id) {
                $customer = Customer::find($payment->cust_id);
                if ($customer && $customer->phone && $customer->sms_enabled) {
                    $custTotalPurchase = Invoice::where('cust_id', $customer->id)->sum('grand_total');
                    $custTotalPayment = Payment::where('cust_id', $customer->id)->where('status', 'approved')->sum('amount');
                    $currentDue = ($customer->old_due + $custTotalPurchase) - $custTotalPayment;

                    $message = "Dear Customer,\n{$customer->customer_name}\nYour payment of {$payment->amount} TK has been successfully received. Your current due: {$currentDue} TK. Thank you. - Radian Agrovet";
                    $this->smsService->sendSms($customer->phone, $message, $customer->id);
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment approved successfully and customer due adjusted.',
                'data' => $payment->fresh(['customer', 'employee', 'approver']),
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Failed to approve payment: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Reject a pending payment request.
     */
    public function reject(Request $request, $id)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation
                ? $user->employee->designation->slug
                : 'admin';

            $hasRejectPerm = $user && (
                $user->hasPermissionTo('Payment-reject') ||
                $user->hasPermissionTo('Developer')
            );

            if (!$hasRejectPerm && !in_array($designation, ['admin', 'super_admin', 'developer', 'rsm', 'manager'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized to reject payments.',
                ], 403);
            }

            $request->validate([
                'rejection_note' => 'required|string|max:500',
            ]);

            $payment = Payment::findOrFail($id);
            $wasApproved = $payment->status === 'approved';

            DB::beginTransaction();

            $payment->update([
                'status' => 'rejected',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'rejection_note' => $request->input('rejection_note'),
            ]);

            // If it was previously approved and now rejected, re-sync dues
            if ($wasApproved && !empty($payment->cust_id)) {
                InvoiceDueService::syncCustomerInvoiceDues((int)$payment->cust_id);
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Payment rejected successfully.',
                'data' => $payment->fresh(['customer', 'employee', 'approver']),
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Failed to reject payment: ' . $e->getMessage(),
            ]);
        }
    }
}
