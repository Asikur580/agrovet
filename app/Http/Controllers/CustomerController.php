<?php

namespace App\Http\Controllers;

use Exception;
use App\Models\Customer;
use App\Models\Relation;
use App\Models\Employee;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user(); // logged-in user

            $customersQuery = Customer::with('employee:id,name')
                ->withSum('invoices as total_purchases', 'grand_total')
                ->withSum(['payments as total_payments' => function ($q) {
                    $q->where('status', 'approved');
                }], 'amount')
                ->withSum(['payments as pending_payments' => function ($q) {
                    $q->where('status', 'pending');
                }], 'amount');

            if ($user->employee->designation->slug == 'admin') {
                // Admin sees all customers
                $customers = $customersQuery->get();
            } elseif ($user->employee->designation->slug == 'officer') {
                // Officer sees own customers
                $customers = $customersQuery->where('employee_id', $user->employee->id)->get();

            } elseif ($user->employee->designation->slug == 'manager') {
                // Manager sees customers of officers under them
                $officerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $customers = $customersQuery->whereIn('employee_id', $officerIds)->get();
            } elseif ($user->employee->designation->slug == 'rsm') {
                // RSM sees customers of managers and their officers
                $managerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $officerIds = Relation::whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds);
                $customers = $customersQuery->whereIn('employee_id', $allEmployeeIds)->get();
            } else {
                // Others cannot see customers
                $customers = collect();
            }

            // Calculate due for each customer
            $customers = $customers->map(function ($customer) {
                $customer->due = (($customer->old_due ?? 0) + ($customer->total_purchases ?? 0)) - ($customer->total_payments ?? 0);
                return $customer;
            });

            return response()->json([
                'status' => true,
                'message' => 'Customers retrieved successfully',
                'data' => $customers,
            ]);

        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve customers',
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function customerByEmployee($id)
    {
        try {
            $customers = Customer::with('employee:id,name')
                ->withSum('invoices as total_purchases', 'grand_total')
                ->withSum(['payments as total_payments' => function ($q) {
                    $q->where('status', 'approved');
                }], 'amount')
                ->withSum(['payments as pending_payments' => function ($q) {
                    $q->where('status', 'pending');
                }], 'amount')
                ->where('employee_id', $id)
                ->get();

            $customers = $customers->map(function ($customer) {
                $customer->due = (($customer->old_due ?? 0) + ($customer->total_purchases ?? 0)) - ($customer->total_payments ?? 0);
                return $customer;
            });

            return response()->json([
                'status' => true,
                'message' => 'customers by employee retrieved successfully',
                'data' => $customers,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve customers',
                'error' => $e->getMessage()
            ]);
        }
    }

    public function store(Request $request)
    {
        try {
            // Validate the incoming data
            $validatedData = $request->validate([
                'employee_id' => 'required|integer|exists:employees,id',
                'customer_name' => 'required|string|max:255',
                'proprietor_name' => 'required|string|max:255',
                'phone' => 'required|string|max:20',
                'address' => 'required|string|max:255',
                'credit_limit' => 'nullable|numeric|min:0',
                'old_due' => 'nullable|numeric|min:0',
                'payment_type' => 'nullable|in:cash,credit,both',
            ]);

            if (empty($validatedData['payment_type'])) {
                $validatedData['payment_type'] = 'both';
            }


            // Fetch the employee and their designation
            $employee = Employee::with('designation')->findOrFail($validatedData['employee_id']);

            // Check if the designation is 'Officer'
            if ($employee->designation->slug !== 'officer') {
                return response()->json([
                    'status' => false,
                    'message' => 'Only employees with the Officer designation can be associated with customers.',
                ]);
            }

            // Handle the image upload if provided
            if ($request->hasFile('image')) {
                $validatedData['image'] = $this->uploadCustomerFile($request->file('image'), 'customers', 'customer');
            }

            // Handle trade license upload if provided
            if ($request->hasFile('trade_license')) {
                $validatedData['trade_license'] = $this->uploadCustomerFile($request->file('trade_license'), 'customers/documents', 'trade_license');
            }

            // Handle NID upload if provided
            if ($request->hasFile('nid')) {
                $validatedData['nid'] = $this->uploadCustomerFile($request->file('nid'), 'customers/documents', 'nid');
            }

            $latestCustomer = Customer::orderBy('id', 'desc')->first();

            $startingNumber = 1;

            if ($latestCustomer && $latestCustomer->customer_id) {
                // Extract the part after the slash (e.g., "0001" from "RA18/0001")
                $parts = explode('/', $latestCustomer->customer_id);
                $numberPart = end($parts);
                
                // Keep only numeric characters just in case
                $numericPart = preg_replace('/[^0-9]/', '', $numberPart);
                
                if (is_numeric($numericPart)) {
                    $startingNumber = (int) $numericPart + 1;
                }
            }

            // Format with zero padding (e.g., RA18/0001, RA18/0015)
            $validatedData['customer_id'] = 'RA18/' . str_pad($startingNumber, 4, '0', STR_PAD_LEFT);

            // Create the customer
            $customer = Customer::create($validatedData);

            // Recalculate employee credit limit
            $employee->recalculateCreditLimit();

            return response()->json([
                'status' => true,
                'message' => 'Customer created successfully',
                'data' => $customer,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to create customer',
                'error' => $e->getMessage(),
            ]);
        }
    }
    public function show($id)
    {
        try {
            $customer = Customer::findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Customer retrieved successfully',
                'data' => $customer,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve customer',
                'error' => $e->getMessage()
            ]);
        }
    }
    public function update(Request $request, $id)
    {
        try {
            // Validate the incoming data
            $validatedData = $request->validate([
                'employee_id' => 'required|integer|exists:employees,id',
                'customer_name' => 'required|string|max:255',
                'proprietor_name' => 'required|string|max:255',
                'phone' => 'required|string|max:20', // Exclude the current record
                'address' => 'required|string|max:255',
                'old_due' => 'required|numeric|min:0',
                'credit_limit' => 'required|numeric|min:0',
                'payment_type' => 'nullable|in:cash,credit,both',
            ]);

            if (empty($validatedData['payment_type'])) {
                $validatedData['payment_type'] = 'both';
            }

            // Fetch the employee and their designation
            $employee = Employee::with('designation')->findOrFail($validatedData['employee_id']);

            // Check if the designation is 'Officer'
            if ($employee->designation->slug !== 'officer') {
                return response()->json([
                    'status' => false,
                    'message' => 'Only employees with the Officer designation can be associated with customers.',
                ]);
            }

            // Find the customer by ID
            $customer = Customer::findOrFail($id);
            $oldEmployeeId = $customer->employee_id;

            // Handle image removal or upload
            if ($request->boolean('remove_image')) {
                if ($customer->image && file_exists(storage_path('app/public/' . $customer->image))) {
                    unlink(storage_path('app/public/' . $customer->image));
                }
                $validatedData['image'] = null;
            } elseif ($request->hasFile('image')) {
                if ($customer->image && file_exists(storage_path('app/public/' . $customer->image))) {
                    unlink(storage_path('app/public/' . $customer->image));
                }
                $validatedData['image'] = $this->uploadCustomerFile($request->file('image'), 'customers', 'customer');
            }

            // Handle trade license removal or upload
            if ($request->boolean('remove_trade_license')) {
                if ($customer->trade_license && file_exists(storage_path('app/public/' . $customer->trade_license))) {
                    unlink(storage_path('app/public/' . $customer->trade_license));
                }
                $validatedData['trade_license'] = null;
            } elseif ($request->hasFile('trade_license')) {
                if ($customer->trade_license && file_exists(storage_path('app/public/' . $customer->trade_license))) {
                    unlink(storage_path('app/public/' . $customer->trade_license));
                }
                $validatedData['trade_license'] = $this->uploadCustomerFile($request->file('trade_license'), 'customers/documents', 'trade_license');
            }

            // Handle NID removal or upload
            if ($request->boolean('remove_nid')) {
                if ($customer->nid && file_exists(storage_path('app/public/' . $customer->nid))) {
                    unlink(storage_path('app/public/' . $customer->nid));
                }
                $validatedData['nid'] = null;
            } elseif ($request->hasFile('nid')) {
                if ($customer->nid && file_exists(storage_path('app/public/' . $customer->nid))) {
                    unlink(storage_path('app/public/' . $customer->nid));
                }
                $validatedData['nid'] = $this->uploadCustomerFile($request->file('nid'), 'customers/documents', 'nid');
            }

            // Update the customer with the validated data
            $customer->update($validatedData);

            // Recalculate new employee's credit limit
            $employee->recalculateCreditLimit();

            // If employee changed, recalculate old employee's credit limit too
            if ($oldEmployeeId != $validatedData['employee_id']) {
                $oldEmployee = Employee::find($oldEmployeeId);
                if ($oldEmployee) {
                    $oldEmployee->recalculateCreditLimit();
                }
            }

            // Return a successful response
            return response()->json([
                'status' => true,
                'message' => 'Customer updated successfully',
                'data' => $customer,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to update customer',
                'error' => $e->getMessage()
            ]);
        }
    }
    public function destroy($id)
    {
        try {
            $customer = Customer::findOrFail($id);
            $employeeId = $customer->employee_id;

            // Delete the old image if it exists
            if ($customer->image && file_exists(storage_path('app/public/' . $customer->image))) {
                unlink(storage_path('app/public/' . $customer->image));
            }
            if ($customer->trade_license && file_exists(storage_path('app/public/' . $customer->trade_license))) {
                unlink(storage_path('app/public/' . $customer->trade_license));
            }
            if ($customer->nid && file_exists(storage_path('app/public/' . $customer->nid))) {
                unlink(storage_path('app/public/' . $customer->nid));
            }
            $customer->delete();

            // Recalculate employee credit limit after customer deletion
            $employee = Employee::find($employeeId);
            if ($employee) {
                $employee->recalculateCreditLimit();
            }

            return response()->json([
                'status' => true,
                'message' => 'Customer deleted successfully',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->errorInfo[1] == 1451) { // Foreign key constraint violation
                return response()->json([
                    'status' => false,
                    'message' => 'Cannot delete this customer because it is referenced by another record.',
                ]);
            }
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete customer',
                'error' => $e->getMessage()
            ]);
        }
    }
    public function toggleSms(Request $request, $id)
    {
        try {
            $user = $request->user();
            if ($user) {
                $userPermissions = $user->getDirectPermissions()->pluck('name');
                if (!$userPermissions->contains('Developer') && !$userPermissions->contains('Customer-sms') && !$userPermissions->contains('Customer-sms-toggle')) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You do not have permission to toggle SMS status',
                    ], 403);
                }
            }

            $customer = Customer::findOrFail($id);
            $customer->sms_enabled = !$customer->sms_enabled;
            $customer->save();

            return response()->json([
                'status' => true,
                'message' => 'SMS ' . ($customer->sms_enabled ? 'enabled' : 'disabled') . ' for customer successfully',
                'data' => [
                    'sms_enabled' => $customer->sms_enabled,
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to toggle SMS status',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a single document (image, trade_license, nid) of a customer
     */
    public function deleteDocument(Request $request, $id)
    {
        try {
            $customer = Customer::findOrFail($id);
            $type = $request->input('type');

            if (!in_array($type, ['image', 'trade_license', 'nid'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid document type.',
                ], 422);
            }

            if ($customer->$type && file_exists(storage_path('app/public/' . $customer->$type))) {
                unlink(storage_path('app/public/' . $customer->$type));
            }

            $customer->$type = null;
            $customer->save();

            $label = match ($type) {
                'image' => 'Customer photo',
                'trade_license' => 'Trade license',
                'nid' => 'NID card',
                default => 'Document',
            };

            return response()->json([
                'status' => true,
                'message' => "{$label} deleted successfully",
                'data' => $customer,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete document: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Upload and store file directly without requiring PHP finfo extension
     */
    private function uploadCustomerFile($file, string $directory, string $prefix): string
    {
        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $fileName = $prefix . '_' . time() . '_' . uniqid() . '.' . $extension;
        $targetDir = storage_path('app/public/' . $directory);

        if (!file_exists($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $file->move($targetDir, $fileName);

        return $directory . '/' . $fileName;
    }
}
