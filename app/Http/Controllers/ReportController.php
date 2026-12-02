<?php

namespace App\Http\Controllers;

use Exception;
use Carbon\Carbon;
use App\Models\Cost;
use App\Models\Order;
use App\Models\Salary;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Relation;
use App\Models\Supplier;
use App\Models\StockInOut;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportController extends Controller
{

    public function cashCreditSale(Request $request)
    {
        try {
            $days = $request->days;  // 30,45,60,90
            $fromDate = $request->from_date;
            $toDate = $request->to_date;

            // Base Query
            $query = Invoice::query();

            // -------------------------
            // 🔥 DATE FILTER (Priority: Specific Range > Predefined Days)
            // -------------------------
            if ($fromDate && $toDate) {
                $query->whereBetween('sale_date', [
                    Carbon::parse($fromDate)->startOfDay(),
                    Carbon::parse($toDate)->endOfDay()
                ]);
            } elseif ($days) {
                $startDate = Carbon::now()->subDays($days)->startOfDay();
                $endDate = Carbon::now()->endOfDay();
                $query->whereBetween('sale_date', [$startDate, $endDate]);
            }

            // -------------------------
            // 🔥 AGGREGATE TOTALS IN DB
            // -------------------------
            $totals = $query->select('sale_type', DB::raw('SUM(grand_total) as total'))
                ->groupBy('sale_type')
                ->pluck('total', 'sale_type');

            $cashTotal = $totals->get('cash', 0);
            $creditTotal = $totals->get('credit', 0);

            return response()->json([
                'status' => true,
                'message' => 'Cash credit sale report fetched successfully',
                'data' => [
                    'cash_total' => (float) $cashTotal,
                    'credit_total' => (float) $creditTotal,
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    public function productReport($id)
    {
        $productDetails = Product::findOrFail($id);

        $productSales = DB::table('invoice_products')
            ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
            ->join('customers', 'invoices.cust_id', '=', 'customers.id')
            ->select(
                'invoices.sale_date',
                'customers.customer_name',
                'invoice_products.quantity',
                'invoice_products.bonus_qty',
                'invoice_products.unit_price',
                'invoices.total_price',
                'invoices.grand_total',
                'invoices.discount',
                'invoices.less',

                // item_amount
                DB::raw('
                    (invoice_products.quantity * invoice_products.unit_price)
                    as item_amount
                '),

                // discount = (item_amount / total_amount) * discount
                DB::raw('
                    ROUND(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / invoices.total_price
                        ) * invoices.discount
                    , 2)
                    as item_discount
                '),

                // less = (item_amount / total_amount) * less
                DB::raw('
                    ROUND(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / invoices.total_price
                        ) * invoices.less
                    , 2)
                    as item_less
                '),

                // net_amount = item_amount - discount - less
                DB::raw('
                    ROUND(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                    , 2)
                    as net_amount
                ')
            )
            ->where('invoice_products.product_id', $id)
            ->orderBy('invoices.sale_date', 'asc')
            ->get();



        return response()->json([
            'status' => true,
            'message' => 'Product sale report retrieved successfully',
            'data' => [
                'product_details' => $productDetails,
                'product_sales' => $productSales
            ]
        ]);
    }

    public function customerReport($id)
    {
        // Get customer details by ID
        $customerDetails = Customer::find($id);

        // Check if the customer exists
        if (!$customerDetails) {
            return response()->json([
                'status' => false,
                'message' => 'Customer not found'
            ], 404);
        }

        // Get all invoices for the specific customer, ordered by sale date
        $customerInvoices = DB::table('invoices')
            ->join('customers', 'invoices.cust_id', '=', 'customers.id')
            ->select(
                'invoices.invoiceId',
                'invoices.sale_date',
                'invoices.grand_total',
                'invoices.due'
            )
            ->where('invoices.cust_id', $id)
            ->orderBy('invoices.sale_date', 'asc')
            ->get();

        // 1. Total Purchases (Total amount spent by the customer)
        $totalPurchases = $customerInvoices->sum('grand_total'); // Sum of grand_total from the invoices

        // 2. Total Payments Made by the customer (Approved only)
        $totalPayments = Payment::where('cust_id', $id)
            ->where('status', 'approved')
            ->sum('amount');

        // 3. Pending Payments awaiting approval
        $pendingPayments = Payment::where('cust_id', $id)
            ->where('status', 'pending')
            ->sum('amount');

        $oldDue = $customerDetails->old_due;

        // Return the data in the response
        return response()->json([
            'status' => true,
            'message' => 'Customer report retrieved successfully',
            'data' => [
                'customer_details' => $customerDetails,
                'customer_invoices' => $customerInvoices,
                'total_purchases' => number_format($totalPurchases, 2, '.', ''),
                'total_payments' => number_format($totalPayments, 2, '.', ''),
                'pending_payments' => number_format($pendingPayments, 2, '.', ''),
                'total_due' => number_format($totalPurchases - $totalPayments + $oldDue, 2, '.', '')
            ]
        ]);
    }

    public function customerWiseSalesReport(Request $request)
    {
        try {
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $days = $request->days;

            $query = Customer::query();

            // Filter customers who have invoices in the requested range
            if ($fromDate && $toDate) {
                $query->whereHas('invoices', function ($q) use ($fromDate, $toDate) {
                    $q->whereBetween('sale_date', [
                        Carbon::parse($fromDate)->startOfDay(),
                        Carbon::parse($toDate)->endOfDay()
                    ]);
                });
            } elseif ($days) {
                $query->whereHas('invoices', function ($q) use ($days) {
                    $q->whereBetween('sale_date', [
                        Carbon::now()->subDays($days)->startOfDay(),
                        Carbon::now()->endOfDay()
                    ]);
                });
            }

            $customers = $query->withSum([
                'invoices as total_purchases' => function ($q) use ($fromDate, $toDate, $days) {
                    if ($fromDate && $toDate) {
                        $q->whereBetween('sale_date', [
                            Carbon::parse($fromDate)->startOfDay(),
                            Carbon::parse($toDate)->endOfDay()
                        ]);
                    } elseif ($days) {
                        $q->whereBetween('sale_date', [
                            Carbon::now()->subDays($days)->startOfDay(),
                            Carbon::now()->endOfDay()
                        ]);
                    }
                }
            ], 'grand_total')
                ->withCount([
                    'invoices as total_invoices' => function ($q) use ($fromDate, $toDate, $days) {
                        if ($fromDate && $toDate) {
                            $q->whereBetween('sale_date', [
                                Carbon::parse($fromDate)->startOfDay(),
                                Carbon::parse($toDate)->endOfDay()
                            ]);
                        } elseif ($days) {
                            $q->whereBetween('sale_date', [
                                Carbon::now()->subDays($days)->startOfDay(),
                                Carbon::now()->endOfDay()
                            ]);
                        }
                    }
                ])
                ->withSum([
                    'payments as total_payments' => function ($q) use ($fromDate, $toDate, $days) {
                        if ($fromDate && $toDate) {
                            $q->whereBetween('payment_date', [
                                Carbon::parse($fromDate)->startOfDay(),
                                Carbon::parse($toDate)->endOfDay()
                            ]);
                        } elseif ($days) {
                            $q->whereBetween('payment_date', [
                                Carbon::now()->subDays($days)->startOfDay(),
                                Carbon::now()->endOfDay()
                            ]);
                        }
                    }
                ], 'amount')
                ->get();

            $report = $customers->map(function ($customer) {
                return [
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->customer_name,
                    'phone' => $customer->phone,
                    'total_invoices' => $customer->total_invoices ?? 0,
                    'old_due' => number_format($customer->old_due ?? 0, 2, '.', ''),
                    'total_purchases' => number_format($customer->total_purchases ?? 0, 2, '.', ''),
                    'total_payments' => number_format($customer->total_payments ?? 0, 2, '.', ''),
                    'total_due' => number_format($customer->total_purchases - $customer->total_payments + $customer->old_due ?? 0, 2, '.', ''),
                ];
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer wise sales report retrieved successfully',
                'data' => $report
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve report',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function productWiseSalesReport(Request $request)
    {
        try {
            $fromDate = $request->from_date;
            $toDate = $request->to_date;

            $query = Product::select(
                'products.id',
                'products.name as product_name',
                'products.pack_size',
                // how manay invoice has this product
                DB::raw('COUNT(DISTINCT invoices.id) as total_invoice'),

                // product total qty
                DB::raw('SUM(invoice_products.quantity + invoice_products.bonus_qty) as total_quantity'),

                // total item amount = (quantity * unit_price)
                DB::raw('SUM(invoice_products.quantity * invoice_products.unit_price) as total_item_amount'),

                // total discount = SUM((item_amount / total_amount) * discount)
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.discount
                    ) as total_item_discount
                '),

                // total less = SUM((item_amount / total_amount) * less)
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.less
                    ) as total_item_less
                '),

                // total net_amount = SUM(item_amount - discount - less)
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                    ) as total_amount
                ')

            )
                ->join('invoice_products', 'products.id', '=', 'invoice_products.product_id')
                ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
                ->groupBy('products.id', 'products.name', 'products.pack_size');

            if ($fromDate && $toDate) {
                $from = Carbon::parse($fromDate)->format('Y-m-d');
                $to = Carbon::parse($toDate)->format('Y-m-d');
                $query->where(function ($q) use ($from, $to) {
                    $q->whereBetween('invoices.sale_date', [$from, $to])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$from, $to]);
                });
            } elseif ($request->days) {
                $startDate = Carbon::now()->subDays($request->days)->format('Y-m-d');
                $endDate = Carbon::now()->format('Y-m-d');
                $query->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('invoices.sale_date', [$startDate, $endDate])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$startDate, $endDate]);
                });
            }

            $report = $query->get();

            return response()->json([
                'status' => true,
                'message' => 'Product wise sales report retrieved successfully',
                'data' => $report
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve product wise sales report',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function categoryWiseSalesReport(Request $request)
    {
        try {
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');

            $query = Category::select(
                'categories.id',
                'categories.name as category_name',
                DB::raw('COUNT(DISTINCT invoice_products.invoice_id) as total_invoice'),
                DB::raw('SUM(invoice_products.quantity + invoice_products.bonus_qty) as total_quantity'),
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                    ) as total_amount
                ')
            )
                ->leftJoin('products', 'categories.id', '=', 'products.cat_id')
                ->leftJoin('invoice_products', 'products.id', '=', 'invoice_products.product_id')
                ->leftJoin('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
                ->groupBy('categories.id', 'categories.name');

            if ($fromDate && $toDate) {
                $from = Carbon::parse($fromDate)->format('Y-m-d');
                $to = Carbon::parse($toDate)->format('Y-m-d');
                $query->where(function ($q) use ($from, $to) {
                    $q->whereBetween('invoices.sale_date', [$from, $to])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$from, $to]);
                });
            } elseif ($request->days) {
                $startDate = Carbon::now()->subDays($request->days)->format('Y-m-d');
                $endDate = Carbon::now()->format('Y-m-d');
                $query->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('invoices.sale_date', [$startDate, $endDate])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$startDate, $endDate]);
                });
            }

            $report = $query->get();

            return response()->json([
                'status' => true,
                'message' => 'Category wise sales report retrieved successfully',
                'data' => $report
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve category wise sales report',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function employeeReport($id)
    {

        // Fetch the employee details along with their own invoices
        $employee = Employee::with('invoices.customer', 'designation')->findOrFail($id);

        // Initialize an empty collection for all related invoices
        $allInvoices = collect([]);

        // If the employee is an RSM
        if ($employee->designation->slug == 'rsm') {
            // Get all Managers related to the RSM
            $managers = DB::table('relations')
                ->where('relation_id', $id)
                ->pluck('employee_id'); // Get related Manager IDs

            // Get all Officers under these Managers
            $officers = DB::table('relations')
                ->whereIn('relation_id', $managers)
                ->pluck('employee_id'); // Get related Officer IDs

            // Get invoices for all Officers
            $officerInvoices = Invoice::with('customer')->whereIn('employee_id', $officers)->get();

            // Merge all officer invoices
            $allInvoices = $allInvoices->merge($officerInvoices);
        }

        // If the employee is a Manager
        elseif ($employee->designation->slug == 'manager') {
            // Get all Officers under this Manager
            $officers = DB::table('relations')
                ->where('relation_id', $id)
                ->pluck('employee_id'); // Get related Officer IDs

            // Get invoices for Officers under the Manager
            $officerInvoices = Invoice::with('customer')->whereIn('employee_id', $officers)->get();

            // Merge all officer invoices
            $allInvoices = $allInvoices->merge($officerInvoices);
        }

        // If the employee is an Officer or any other type
        else {
            // Only fetch their own invoices
            $allInvoices = $allInvoices->merge($employee->invoices);
        }

        // Return the response with employee details and all related invoices
        return response()->json([
            'status' => true,
            'message' => 'Employee and related invoices retrieved successfully',
            'data' => [
                'employee' => $employee, // Employee details
                'invoices' => $allInvoices // Only officer invoices
            ]
        ]);
    }

    public function supplierReport($id)
    {
        // Retrieve the supplier data with its stockInOuts relationship
        $supplier = Supplier::with('stockInOuts.product:id,name')->findOrFail($id);

        // 2. Supplier-wise total purchase amount (for the specific supplier)
        $supplierPurchases = DB::table('stock_in_outs')
            ->join('suppliers', 'stock_in_outs.supplier_id', '=', 'suppliers.id')
            ->where('stock_in_outs.supplier_id', $id)
            ->selectRaw('SUM(stock_in_outs.quantity * stock_in_outs.buy_price) AS total_purchase')
            ->first(); // Get only one supplier's data

        // 3. Supplier-wise total payment amount (for the specific supplier)
        $supplierPayments = DB::table('payments')
            ->where('supplier_id', $id)
            ->selectRaw('SUM(payments.amount) AS total_payment')
            ->first(); // Get only one supplier's payment data

        // Check if purchases or payments data is missing
        $totalPurchase = $supplierPurchases->total_purchase ?? 0;
        $totalPayment = $supplierPayments->total_payment ?? 0;

        // Calculate net due (purchase - payment)
        $netDue = $totalPurchase - $totalPayment;

        // Return the result in JSON format
        return response()->json([
            'status' => true,
            'message' => 'Supplier Report retrieved successfully',
            'data' => [
                'supplier' => $supplier,
                'total_purchase' => $totalPurchase,
                'total_payment' => $totalPayment,
                'net_due' => $netDue,
            ]
        ]);
    }

    public function brandReport(Request $request, $id)
    {
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $days = $request->days;

        // Total sales amount for the brand
        $query = Invoice::join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->join('brands', 'products.brand_id', '=', 'brands.id')
            ->where('brands.id', $id)
            ->groupBy('brands.id', 'brands.name');

        if ($fromDate && $toDate) {
            $query->whereBetween('invoices.sale_date', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay()
            ]);
        } elseif ($days) {
            $query->whereBetween('invoices.sale_date', [
                Carbon::now()->subDays($days)->startOfDay(),
                Carbon::now()->endOfDay()
            ]);
        }

        $salesByBrand = $query->select(
            'brands.name',
            DB::raw('
                SUM(
                    (
                        (invoice_products.quantity * invoice_products.unit_price)
                        / (invoices.total_price + 1e-9)
                    ) * invoices.grand_total
                ) as total_sales
            ')
        )->first();

        // Get total quantity of each product sold under this brand along with sale dates
        $productQuery = Invoice::join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->where('products.brand_id', $id)
            ->groupBy('products.id', 'products.name', 'invoices.sale_date')
            ->orderBy('invoices.sale_date', 'asc');

        if ($fromDate && $toDate) {
            $productQuery->whereBetween('invoices.sale_date', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay()
            ]);
        } elseif ($days) {
            $productQuery->whereBetween('invoices.sale_date', [
                Carbon::now()->subDays($days)->startOfDay(),
                Carbon::now()->endOfDay()
            ]);
        }

        $productSales = $productQuery->select(
            'products.name',
            'invoices.sale_date',
            DB::raw('SUM(invoice_products.quantity + invoice_products.bonus_qty) as total_quantity_sold'),
            DB::raw('
                SUM(
                    (
                        (invoice_products.quantity * invoice_products.unit_price)
                        / (invoices.total_price + 1e-9)
                    ) * invoices.grand_total
                ) as total_amount
            ')
        )->get();

        if (!$salesByBrand) {
            return response()->json([
                'status' => false,
                'message' => 'No sales data found for this brand.',
                'data' => null
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Brand sales report retrieved successfully',
            'data' => [
                'brand_name' => $salesByBrand->name,
                'total_sales' => $salesByBrand->total_sales,
                'products_sold' => $productSales,
                'total_amount' => $productSales->sum('total_amount'),
            ]
        ]);
    }


    public function categoryReport(Request $request, $id)
    {
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $days = $request->days;

        $query = Invoice::join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->join('categories', 'products.cat_id', '=', 'categories.id')
            ->where('categories.id', $id)
            ->groupBy('categories.id', 'categories.name');

        if ($fromDate && $toDate) {
            $query->whereBetween('invoices.sale_date', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay()
            ]);
        } elseif ($days) {
            $query->whereBetween('invoices.sale_date', [
                Carbon::now()->subDays($days)->startOfDay(),
                Carbon::now()->endOfDay()
            ]);
        }

        $salesByCategory = $query->select(
            'categories.name',
            DB::raw('
                SUM(
                    (
                        (invoice_products.quantity * invoice_products.unit_price)
                        / (invoices.total_price + 1e-9)
                    ) * invoices.grand_total
                ) as total_sales
            ')
        )->first();

        // Get total quantity of each product sold under this category along with sale dates
        $productQuery = Invoice::join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->where('products.cat_id', $id)
            ->groupBy('products.id', 'products.name', 'invoices.sale_date')
            ->orderBy('invoices.sale_date', 'asc');

        if ($fromDate && $toDate) {
            $productQuery->whereBetween('invoices.sale_date', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay()
            ]);
        } elseif ($days) {
            $productQuery->whereBetween('invoices.sale_date', [
                Carbon::now()->subDays($days)->startOfDay(),
                Carbon::now()->endOfDay()
            ]);
        }

        $productSales = $productQuery->select(
            'products.name',
            'invoices.sale_date',
            DB::raw('SUM(invoice_products.quantity + invoice_products.bonus_qty) as total_quantity_sold'),
            DB::raw('
                SUM(
                    (
                        (invoice_products.quantity * invoice_products.unit_price)
                        / (invoices.total_price + 1e-9)
                    ) * invoices.grand_total
                ) as total_amount
            ')
        )->get();

        if (!$salesByCategory) {
            return response()->json([
                'status' => false,
                'message' => 'No sales data found for this category.',
                'data' => null
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Category sales report retrieved successfully',
            'data' => [
                'category_name' => $salesByCategory->name,
                'total_sales' => $salesByCategory->total_sales,
                'products_sold' => $productSales,
                'total_amount' => $productSales->sum('total_amount'),
            ]
        ]);
    }

    public function dueInvoice(Request $request)
    {
        $currentDate = Carbon::now();

        // Get filters
        $daysFilter = $request->days; // 30,45,60,90
        $fromDate = $request->from_date;
        $toDate = $request->to_date;
        $customerId = $request->customer_id; // ⭐ NEW

        // Base query: only due invoices
        $invoicesQuery = Invoice::with('employee:id,name', 'customer:id,customer_name')
            ->where('due', '>', 0);

        if ($fromDate && $toDate) {
            $invoicesQuery->whereBetween('sale_date', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay()
            ]);
        } elseif ($daysFilter) {
            $invoicesQuery->whereBetween('sale_date', [
                Carbon::now()->subDays($daysFilter)->startOfDay(),
                Carbon::now()->endOfDay()
            ]);
        }

        // -------------------------
        // 🔥 FILTER 3: CUSTOMER FILTER (NEW)
        // -------------------------
        if ($customerId) {
            $invoicesQuery->where('cust_id', $customerId);
        }

        // Fetch
        $invoices = $invoicesQuery->get();

        if ($invoices->isNotEmpty()) {

            // attach days_since_sale
            $invoicesWithDays = $invoices->map(function ($invoice) use ($currentDate) {
                $saleDate = Carbon::parse($invoice->sale_date);
                $invoice->days_since_sale = $saleDate->diffInDays($currentDate);
                return $invoice;
            });

            return response()->json([
                'status' => true,
                'message' => 'Due invoices retrieved successfully.',
                'data' => $invoicesWithDays
            ]);
        }

        return response()->json([
            'status' => false,
            'message' => 'No due invoices found for the selected filter.',
        ]);
    }

    public function dashboardReport(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation ? $user->employee->designation->slug : 'admin';

            $allowedEmployeeIds = collect();
            if ($user && $user->employee) {
                if ($designation === 'officer') {
                    $allowedEmployeeIds = collect([$user->employee->id]);
                } elseif ($designation === 'manager') {
                    $officerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                    $allowedEmployeeIds = $officerIds->push($user->employee->id);
                } elseif ($designation === 'rsm') {
                    $managerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                    $officerIds = Relation::whereIn('relation_id', $managerIds)->pluck('employee_id');
                    $allowedEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);
                }
            }

            // Invoices query for financial metrics
            $invoiceQuery = Invoice::query();
            if ($allowedEmployeeIds->isNotEmpty()) {
                $invoiceQuery->whereIn('employee_id', $allowedEmployeeIds);
            }

            $todayStr = Carbon::now()->format('Y-m-d');
            $currentMonthKey = Carbon::now()->format('Y-m');

            $todaySales = (float) ((clone $invoiceQuery)->where(function ($q) use ($todayStr) {
                $q->where('sale_date', 'LIKE', "{$todayStr}%")
                  ->orWhereDate('sale_date', $todayStr);
            })->sum('grand_total') ?? 0);

            $todayInvoices = (int) ((clone $invoiceQuery)->where(function ($q) use ($todayStr) {
                $q->where('sale_date', 'LIKE', "{$todayStr}%")
                  ->orWhereDate('sale_date', $todayStr);
            })->count());

            $monthSales = (float) ((clone $invoiceQuery)->where(function ($q) use ($currentMonthKey) {
                $q->where('sale_date', 'LIKE', "{$currentMonthKey}%")
                  ->orWhere(function ($sub) {
                      $sub->whereYear('sale_date', Carbon::now()->year)
                          ->whereMonth('sale_date', Carbon::now()->month);
                  });
            })->sum('grand_total') ?? 0);

            $totalDue = (float) ((clone $invoiceQuery)->sum('due') ?? 0);
            $dueInvoicesCount = (int) ((clone $invoiceQuery)->where('due', '>', 0)->count());

            $lowStockCount = Product::where('quantity', '<=', 10)->count();
            $totalSupplier = 0;
            try {
                if (Schema::hasTable('suppliers')) {
                    $totalSupplier = Supplier::count();
                }
            } catch (Exception $e) {
                $totalSupplier = 0;
            }

            $data = [
                'total_employee' => Employee::where('status', 'active')->count(),
                'total_customer' => Customer::count(),
                'total_supplier' => $totalSupplier,
                'total_order' => Order::count(),
                'today_sales' => round($todaySales, 2),
                'today_invoices' => $todayInvoices,
                'month_sales' => round($monthSales, 2),
                'total_due' => round($totalDue, 2),
                'due_invoices_count' => $dueInvoicesCount,
                'low_stock_count' => $lowStockCount
            ];

            return response()->json([
                'status' => true,
                'message' => 'Dashboard data retrieved successfully.',
                'data' => $data
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve dashboard data.',
                'error' => $e->getMessage()
            ]);
        }
    }


    public function generateProfitLossReport(Request $request)
    {
        // Get the date range from the request
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $days = $request->days;

        $salesQuery = Invoice::query();
        $salaryQuery = Salary::query();
        $costQuery = Cost::query();
        $stockQuery = StockInOut::query();
        $paymentQuery = Payment::query();

        if ($fromDate && $toDate) {
            $start = Carbon::parse($fromDate)->startOfDay();
            $end = Carbon::parse($toDate)->endOfDay();

            $salesQuery->whereBetween('sale_date', [$start, $end]);
            $salaryQuery->whereBetween('month_year', [$start->format('Y-m'), $end->format('Y-m')]);
            $costQuery->whereBetween('cost_date', [$start, $end]);
            $stockQuery->whereBetween('in_out_date', [$start, $end]);
            $paymentQuery->whereBetween('payment_date', [$start, $end]);
        } elseif ($days) {
            $start = Carbon::now()->subDays($days)->startOfDay();
            $end = Carbon::now()->endOfDay();

            $salesQuery->whereBetween('sale_date', [$start, $end]);
            $salaryQuery->whereBetween('month_year', [$start->format('Y-m'), $end->format('Y-m')]);
            $costQuery->whereBetween('cost_date', [$start, $end]);
            $stockQuery->whereBetween('in_out_date', [$start, $end]);
            $paymentQuery->whereBetween('payment_date', [$start, $end]);
        }

        // 1. Calculate Total Revenue (Total Sales)
        $totalRevenue = $salesQuery->sum('grand_total');

        // 2. Calculate Total COGS (Cost of Goods Sold)
        // Only sum quantities for stock that went OUT
        $cogs = $stockQuery->where('in_out', 'in')->sum(DB::raw('quantity * buy_price'));

        // 3. Calculate Operating Expenses (Salary, Costs, etc.)
        $salaries = $salaryQuery->sum('paid_amount');
        
        $employeeAddCostQuery = clone $costQuery;
        $employeeAddCosts = $employeeAddCostQuery->whereNotNull('employee_id')->sum('amount');
        
        $officeCostQuery = clone $costQuery;
        $officeCosts = $officeCostQuery->whereNull('employee_id')->sum('amount');

        // 4. Calculate Net Profit (Total Revenue - Total COGS - Operating Expenses)
        $netProfit = $totalRevenue - $cogs - $salaries - $employeeAddCosts - $officeCosts;

        // Return the result in JSON
        return response()->json([
            'Product Sales' => $totalRevenue,
            'Product Buy Price' => $cogs,
            'Salary Cost' => $salaries,
            'Employee Add Cost' => $employeeAddCosts,
            'Office Cost' => $officeCosts,
            'Net Profit / Loss' => $netProfit
        ]);
    }

    public function nextMonthSalary()
    {
        try {
            // 🔹 Retrieve all employees with basic salary
            $employees = Employee::select('id', 'name', 'basic_salary')->get();

            if ($employees->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No employees found.',
                    'data' => [],
                ]);
            }

            $salaryData = [];

            foreach ($employees as $employee) {
                // 🔹 Last Paid Month ber kora
                $lastPaidMonth = Salary::where('employee_id', $employee->id)->max('month_year');

                if (!$lastPaidMonth) {
                    // 🔹 If No Previous Salary Data, Use Basic Salary from Employee Table
                    $salaryData[] = [
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->name,
                        'month_year' => Carbon::now()->format('Y-m'), // Current Month
                        'basic_salary' => $employee->basic_salary,
                        'advance_amount' => 0,
                        'due_amount' => 0,
                        'payable_amount' => $employee->basic_salary
                    ];
                    continue;
                }

                // 🔹 Next Payable Month
                $nextPayableMonth = Carbon::createFromFormat('Y-m', $lastPaidMonth)->addMonth()->format('Y-m');

                // 🔹 Employee Last Month Salary Calculation
                $salaryInfo = Salary::where('employee_id', $employee->id)
                    ->where('month_year', $lastPaidMonth)
                    ->select(
                        'basic_salary',
                        DB::raw("IF(advance_amount > 0, advance_amount, 0) as advance_amount"),
                        DB::raw("IF(due_amount > 0, due_amount, 0) as due_amount")
                    )
                    ->first();

                if (!$salaryInfo) {
                    $salaryData[] = [
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->name,
                        'month_year' => $nextPayableMonth,
                        'basic_salary' => $employee->basic_salary,
                        'advance_amount' => 0,
                        'due_amount' => 0,
                        'payable_amount' => $employee->basic_salary
                    ];
                    continue;
                }

                // 🔹 Advance amount thakle due amount 0 hobe & vice versa
                $payableAmount = $salaryInfo->basic_salary - $salaryInfo->advance_amount + $salaryInfo->due_amount;

                $salaryData[] = [
                    'employee_id' => $employee->id,
                    'employee_name' => $employee->name,
                    'month_year' => $nextPayableMonth,
                    'basic_salary' => $salaryInfo->basic_salary,
                    'advance_amount' => $salaryInfo->advance_amount,
                    'due_amount' => $salaryInfo->due_amount,
                    'payable_amount' => $payableAmount
                ];
            }

            // 🔹 API Response
            return response()->json([
                'status' => true,
                'message' => "Next month salary details for all employees",
                'data' => $salaryData,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve salary details.',
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function lowStockAlerts(Request $request)
    {
        try {
            // Get the low stock threshold from the request, or use default (10)
            $lowStockThreshold = $request->input('threshold', 10);

            $lowStockProducts = Product::where('quantity', '<=', $lowStockThreshold)
                ->select('id', 'name', 'pack_size', 'quantity')
                ->get()
                ->map(function ($product) {
                    return [
                        'product_name' => $product->name,
                        'pack_size' => $product->pack_size,
                        'current_stock' => $product->quantity,
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Low stock products retrieved successfully.',
                'low_stock_alerts' => $lowStockProducts,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve low stock alerts.',
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function generateSalesReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Calculate Total Sales
        $totalSales = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->sum('grand_total');

        // 2. Calculate Sales by Product/Category
        $salesByProduct = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->groupBy('products.name')
            ->selectRaw('products.name, SUM(invoice_products.quantity * invoice_products.unit_price) as total_sales')
            ->get();

        $salesByCategory = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->join('invoice_products', 'invoices.id', '=', 'invoice_products.invoice_id')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->join('categories', 'products.cat_id', '=', 'categories.id')
            ->groupBy('categories.name')
            ->selectRaw('categories.name, SUM(invoice_products.quantity * invoice_products.unit_price) as total_sales')
            ->get();

        // 3. Sales by Customer
        $salesByCustomer = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->join('customers', 'invoices.cust_id', '=', 'customers.id')
            ->groupBy('customers.customer_name')
            ->selectRaw('customers.customer_name, SUM(invoices.grand_total) as total_sales')
            ->get();

        // 4. Sales by Employee
        $salesByEmployee = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->join('employees', 'invoices.employee_id', '=', 'employees.id')
            ->groupBy('employees.name')
            ->selectRaw('employees.name, SUM(invoices.grand_total) as total_sales')
            ->get();

        // Return the result in JSON
        return response()->json([
            'total_sales' => $totalSales,
            'sales_by_product' => $salesByProduct,
            'sales_by_category' => $salesByCategory,
            'sales_by_customer' => $salesByCustomer,
            'sales_by_employee' => $salesByEmployee,
        ]);
    }

    public function generatePaymentReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Total Payments Received
        $totalPaymentsReceived = Payment::whereBetween('payment_date', [$fromDate, $toDate])
            ->sum('amount');

        // 2. Outstanding Dues (Total unpaid amount)
        $outstandingDues = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->where('due', '>', 0)
            ->sum('due');

        // 3. Paid Amount vs Due Amount (For each customer)
        $paymentsVsDues = Customer::with([
            'invoices' => function ($query) use ($fromDate, $toDate) {
                $query->whereBetween('sale_date', [$fromDate, $toDate]);
            }
        ])->get()->map(function ($customer) {
            $grand_total = $customer->invoices->sum('grand_total');
            $totalPaid = $customer->invoices->sum('paid');
            $totalDue = $customer->invoices->sum('due');
            return [
                'customer_name' => $customer->customer_name,
                'grand_total' => $grand_total,
                'total_paid' => $totalPaid,
                'total_due' => $totalDue,
            ];
        });

        // 4. Customer-wise Outstanding Payments
        $outstandingPayments = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->where('invoices.due', '>', 0)
            ->join('customers', 'invoices.cust_id', '=', 'customers.id')
            ->groupBy('customers.customer_name')
            ->selectRaw('customers.customer_name, SUM(invoices.due) as total_due')
            ->get();

        // Return the result in JSON
        return response()->json([
            'total_payments_received' => $totalPaymentsReceived,
            'outstanding_dues' => $outstandingDues,
            'payments_vs_dues' => $paymentsVsDues,
            'outstanding_payments_by_customer' => $outstandingPayments,
        ]);
    }

    public function generateInventoryReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Current Stock Level (Available Quantity)
        $currentStockLevels = Product::select('id', 'name', 'quantity')
            ->get()
            ->map(function ($product) {
                return [
                    'product_name' => $product->name,
                    'current_stock' => $product->quantity,
                ];
            });

        // 2. Stock In/Out Movements
        $stockMovements = StockInOut::whereBetween('in_out_date', [$fromDate, $toDate])
            ->select('product_id', 'in_out', 'quantity', 'in_out_date')
            ->get()
            ->groupBy('product_id')
            ->map(function ($movements) {
                return [
                    'stock_in' => $movements->where('in_out', 'in')->sum('quantity'),
                    'stock_out' => $movements->where('in_out', 'out')->sum('quantity'),
                    'total_stock_movement' => $movements->sum('quantity'),
                ];
            });

        // 3. Low Stock Alerts (Define a threshold, e.g., 10 items)
        $lowStockThreshold = 10;
        $lowStockProducts = Product::where('quantity', '<=', $lowStockThreshold)
            ->select('id', 'name', 'quantity')
            ->get()
            ->map(function ($product) {
                return [
                    'product_name' => $product->name,
                    'current_stock' => $product->quantity,
                ];
            });

        // Return the result in JSON
        return response()->json([
            'current_stock_levels' => $currentStockLevels,
            'stock_movements' => $stockMovements,
            'low_stock_alerts' => $lowStockProducts,
        ]);
    }

    public function generateEmployeePerformanceReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Employee Salary Details
        $salaryDetails = Salary::whereBetween('created_at', [$fromDate, $toDate])
            ->with('employee') // Assuming the relationship is defined
            ->get()
            ->map(function ($salary) {
                return [
                    'employee_name' => $salary->employee->name,
                    'basic_salary' => $salary->basic_salary,
                    'paid_amount' => $salary->paid_amount,
                    'advance_amount' => $salary->advance_amount,
                    'due_amount' => $salary->due_amount,
                ];
            });

        // 2. Employee Performance (Sales made by each employee)
        $employeePerformance = Invoice::whereBetween('sale_date', [$fromDate, $toDate])
            ->join('employees', 'invoices.employee_id', '=', 'employees.id')
            ->selectRaw('employees.name as employee_name, SUM(invoices.grand_total) as total_sales')
            ->groupBy('employees.name')
            ->get();

        // 3. Salary Due/Paid Amount
        $salaryDuePaid = Salary::whereBetween('created_at', [$fromDate, $toDate])
            ->with('employee')
            ->get()
            ->map(function ($salary) {
                return [
                    'employee_name' => $salary->employee->name,
                    'salary_due' => $salary->due_amount,
                    'salary_paid' => $salary->paid_amount,
                ];
            });

        // Return the report data as JSON
        return response()->json([
            'salary_details' => $salaryDetails,
            'employee_performance' => $employeePerformance,
            'salary_due_paid' => $salaryDuePaid,
        ]);
    }

    public function generateExpenseReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Total Operational Costs (Sum of all costs)
        $totalOperationalCosts = Cost::whereBetween('cost_date', [$fromDate, $toDate])
            ->sum('amount');

        // 2. Costs by Categories
        $costByCategories = Cost::whereBetween('cost_date', [$fromDate, $toDate])
            ->join('cost_categories', 'costs.cost_cat_id', '=', 'cost_categories.id')
            ->selectRaw('cost_categories.name as category, SUM(costs.amount) as total_cost')
            ->groupBy('cost_categories.name')
            ->get();


        // 4. Salaries as part of Expenses
        $totalSalariesPaid = Salary::whereBetween('created_at', [$fromDate, $toDate])
            ->sum('paid_amount');

        // Return the report data as JSON
        return response()->json([
            'total_operational_costs' => $totalOperationalCosts,
            'cost_by_categories' => $costByCategories,
            'total_salaries_paid' => $totalSalariesPaid,
        ]);
    }

    public function generateCashFlowReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Cash Inflows (Total Payments Received from Customers)
        $cashInflows = Payment::whereBetween('payment_date', [$fromDate, $toDate])
            ->sum('amount');

        // 2. Cash Outflows
        // - Payments made to suppliers
        $supplierPayments = Payment::whereBetween('payment_date', [$fromDate, $toDate])
            ->whereNotNull('supplier_id')
            ->sum('amount');

        // - Salaries Paid to Employees
        $salariesPaid = Salary::whereBetween('created_at', [$fromDate, $toDate])
            ->sum('paid_amount');

        // - Other Business Expenses (from costs table)
        $businessExpenses = Cost::whereBetween('cost_date', [$fromDate, $toDate])
            ->sum('amount');

        // 3. Total Cash Outflows (Sum of all outflows)
        $totalCashOutflows = $supplierPayments + $salariesPaid + $businessExpenses;

        // 4. Net Cash Flow (Cash Inflows - Cash Outflows)
        $netCashFlow = $cashInflows - $totalCashOutflows;

        // Return the report data as JSON
        return response()->json([
            'cash_inflows' => $cashInflows,
            'cash_outflows' => [
                'supplier_payments' => $supplierPayments,
                'salaries_paid' => $salariesPaid,
                'business_expenses' => $businessExpenses,
                'total_outflows' => $totalCashOutflows
            ],
            'net_cash_flow' => $netCashFlow
        ]);
    }

    public function generateAccountsReport(Request $request)
    {
        // Get the date range from the request (optional)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Accounts Receivable (Total Outstanding Dues from Customers)
        $accountsReceivable = Invoice::when($fromDate && $toDate, function ($query) use ($fromDate, $toDate) {
            return $query->whereBetween('sale_date', [$fromDate, $toDate]);
        })
            ->where('due', '>', 0)
            ->sum('due');

        // 2. Accounts Payable (Total Outstanding Dues to Suppliers)
        $accountsPayable = Payment::when($fromDate && $toDate, function ($query) use ($fromDate, $toDate) {
            return $query->whereBetween('payment_date', [$fromDate, $toDate]);
        })
            ->whereNotNull('supplier_id')
            ->sum('amount');

        // 3. Receivables vs Payables (Difference)
        $netReceivablePayable = $accountsReceivable - $accountsPayable;

        // 4. Customer-wise Outstanding Receivables
        $customerReceivables = Invoice::where('invoices.due', '>', 0)
            ->join('customers', 'invoices.cust_id', '=', 'customers.id')
            ->groupBy('customers.customer_name')
            ->selectRaw('customers.customer_name, SUM(invoices.due) as total_due')
            ->get();

        // 5. Supplier-wise Outstanding Payables
        $supplierPayables = Payment::whereNotNull('supplier_id')
            ->join('suppliers', 'payments.supplier_id', '=', 'suppliers.id')
            ->groupBy('suppliers.company_name')
            ->selectRaw('suppliers.company_name, SUM(payments.amount) as total_pay')
            ->get();

        // Return the report data as JSON
        return response()->json([
            'accounts_receivable' => $accountsReceivable,
            'accounts_payable' => $accountsPayable,
            'net_receivable_vs_payable' => $netReceivablePayable,
            'customer_outstanding_dues' => $customerReceivables,
            'supplier_outstanding_pay' => $supplierPayables,
        ]);
    }

    public function generateProductProfitabilityReport(Request $request)
    {
        // Get the date range from the request
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // Fetch product profitability
        $productProfitability = DB::table('invoice_products')
            ->join('products', 'invoice_products.product_id', '=', 'products.id')
            ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
            ->whereBetween('invoices.sale_date', [$fromDate, $toDate])
            ->groupBy('products.id', 'products.name')
            ->selectRaw(
                'products.name AS product_name,
                 SUM(invoice_products.quantity * invoice_products.unit_price) AS total_revenue,
                 SUM(invoice_products.quantity * products.buy_price) AS total_cogs,
                 (SUM(invoice_products.quantity * invoice_products.unit_price) - SUM(invoice_products.quantity * products.buy_price)) AS total_profit,
                 ((SUM(invoice_products.quantity * invoice_products.unit_price) - SUM(invoice_products.quantity * products.buy_price)) / SUM(invoice_products.quantity * invoice_products.unit_price)) * 100 AS profit_margin'
            )
            ->get();

        // Return JSON response
        return response()->json([
            'product_profitability' => $productProfitability
        ]);
    }


    public function generateSupplierReport(Request $request)
    {
        // Get the date range from the request (e.g., from_date, to_date)
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // 1. Total Payments Made (Total payments to suppliers)
        $totalPaymentsMade = Payment::whereBetween('payment_date', [$fromDate, $toDate])
            ->whereNotNull('supplier_id')
            ->sum('amount');

        // 2. Supplier-wise total purchase amount
        $supplierPurchases = DB::table('stock_in_outs')
            ->join('suppliers', 'stock_in_outs.supplier_id', '=', 'suppliers.id')
            ->whereBetween('stock_in_outs.in_out_date', [$fromDate, $toDate])
            ->groupBy('suppliers.id', 'suppliers.company_name')
            ->selectRaw('suppliers.id, suppliers.company_name AS supplier_name, 
                     SUM(stock_in_outs.quantity * stock_in_outs.buy_price) AS total_purchase')
            ->get();

        // 3. Supplier-wise total payment amount
        $supplierPayments = DB::table('payments')
            ->join('suppliers', 'payments.supplier_id', '=', 'suppliers.id')
            ->whereBetween('payments.payment_date', [$fromDate, $toDate])
            ->groupBy('suppliers.id', 'suppliers.company_name')
            ->selectRaw('suppliers.id, suppliers.company_name AS supplier_name, 
                     SUM(payments.amount) AS total_payment')
            ->get();

        // 4. Merging the two datasets (purchases and payments)
        $report = $supplierPurchases->map(function ($purchase) use ($supplierPayments) {
            // Find the matching payment record by supplier ID
            $payment = $supplierPayments->firstWhere('id', $purchase->id);
            return [
                'supplier_name' => $purchase->supplier_name,
                'total_purchase' => $purchase->total_purchase,
                'total_payment' => $payment->total_payment ?? 0, // Default 0 if no payment found
                'net_due' => $purchase->total_purchase - ($payment->total_payment ?? 0),
            ];
        });

        // 5. Supplier-wise Payments (For payments in date range)
        // $supplierPaymentsAndDues = Supplier::with(['payments' => function ($query) use ($fromDate, $toDate) {
        //     $query->whereBetween('payment_date', [$fromDate, $toDate]);
        // }])->get()->map(function ($supplier) {
        //     $totalPaid = $supplier->payments->sum('amount');
        //     return [
        //         'supplier_name' => $supplier->company_name,
        //         'total_paid' => $totalPaid,
        //     ];
        // });

        // Return the combined result in JSON
        return response()->json([
            'total_payments_made' => $totalPaymentsMade,
            'supplier_report' => $report,
            //'supplier_payments_and_dues' => $supplierPaymentsAndDues,
        ]);
    }


    public function customerReport2($customerId)
    {
        // Get the customer details
        $customer = Customer::findOrFail($customerId);

        // 1. Total Purchases (Total amount spent by the customer)
        $totalPurchases = Invoice::where('cust_id', $customerId)
            ->sum(DB::raw('grand_total')); // Total spent on all invoices

        // 2. Total Payments Made by the customer
        $totalPayments = Payment::where('cust_id', $customerId)
            ->sum('amount'); // Total payments made by the customer

        // 3. Outstanding Due (Total unpaid amount)
        $totalDue = Invoice::where('cust_id', $customerId)
            ->where('due', '>', 0)  // Filter only the unpaid dues
            ->sum('due'); // Total outstanding du        

        // Return JSON response with the customer report
        return response()->json([
            'status' => true,
            'message' => 'Customer report retrieved successfully',
            'data' => [
                'customer_name' => $customer->customer_name,
                'total_purchases' => $totalPurchases,
                'total_payments' => $totalPayments,
                'total_due' => $totalDue,
            ]
        ]);
    }

    public function report($id)
    {
    }

    /**
     * Product-wise sales report with role-based access control.
     *
     * Officer: sees only their own product-wise sales
     * Manager: sees sales of officers under them (can filter by employee_id)
     * RSM: sees sales of all officers under their managers (can filter by employee_id)
     * Admin: sees everything (can filter by employee_id)
     *
     * Query params: ?employee_id=5&from_date=2026-01-01&to_date=2026-06-21&days=30
     */
    public function productWiseSalesByRole(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user->employee->designation->slug;

            $fromDate = $request->from_date;
            $toDate = $request->to_date;
            $days = $request->days;
            $filterEmployeeId = $request->employee_id;

            // -----------------------------------------------
            // Step 1: Determine allowed employee IDs based on role
            // -----------------------------------------------
            $allowedEmployeeIds = collect();

            if (in_array($designation, ['admin', 'super_admin', 'developer'])) {
                // Admin can see all — no restriction on employee IDs
                if ($filterEmployeeId) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                }
                // If no filter, $allowedEmployeeIds stays empty => no where clause applied

            } elseif ($designation === 'officer') {
                // Officer can only see their own sales
                $allowedEmployeeIds = collect([$user->employee->id]);

            } elseif ($designation === 'manager') {
                // Manager sees themselves and officers under them
                $officerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $allowedEmployeeIds = $officerIds->push($user->employee->id);

                if ($filterEmployeeId && $allowedEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                }

            } elseif ($designation === 'rsm') {
                // RSM sees themselves, managers, and officers under them
                $managerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $officerIds = Relation::whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);

                if ($filterEmployeeId && $allEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                } else {
                    $allowedEmployeeIds = $allEmployeeIds;
                }
            } else {
                return response()->json([
                    'status' => true,
                    'message' => 'No sales data available for your role.',
                    'data' => [],
                ]);
            }

            // -----------------------------------------------
            // Step 2: Build the product-wise sales query
            // -----------------------------------------------
            $query = Product::select(
                'products.id',
                'products.name as product_name',
                'products.pack_size',
                DB::raw('COUNT(DISTINCT invoices.id) as total_invoice'),
                DB::raw('SUM(invoice_products.quantity + invoice_products.bonus_qty) as total_quantity'),
                DB::raw('SUM(invoice_products.quantity * invoice_products.unit_price) as total_item_amount'),
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.discount
                    ) as total_item_discount
                '),
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.less
                    ) as total_item_less
                '),
                DB::raw('
                    SUM(
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                    ) as total_amount
                '),
                DB::raw("
                    SUM(
                        CASE WHEN invoices.sale_type = 'cash' THEN
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                        ELSE 0 END
                    ) as total_cash_sale
                "),
                DB::raw("
                    SUM(
                        CASE WHEN invoices.sale_type = 'credit' THEN
                        (
                            (invoice_products.quantity * invoice_products.unit_price)
                            / (invoices.total_price + 1e-9)
                        ) * invoices.grand_total
                        ELSE 0 END
                    ) as total_credit_sale
                ")
            )
                ->join('invoice_products', 'products.id', '=', 'invoice_products.product_id')
                ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
                ->groupBy('products.id', 'products.name', 'products.pack_size');

            // Apply employee filter (role-based)
            if ($allowedEmployeeIds->isNotEmpty()) {
                $query->whereIn('invoices.employee_id', $allowedEmployeeIds);
            }

            // Apply date range filter
            if ($fromDate && $toDate) {
                $from = Carbon::parse($fromDate)->format('Y-m-d');
                $to = Carbon::parse($toDate)->format('Y-m-d');
                $query->where(function ($q) use ($from, $to) {
                    $q->whereBetween('invoices.sale_date', [$from, $to])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$from, $to]);
                });
            } elseif ($days) {
                $startDate = Carbon::now()->subDays($days)->format('Y-m-d');
                $endDate = Carbon::now()->format('Y-m-d');
                $query->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('invoices.sale_date', [$startDate, $endDate])
                      ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$startDate, $endDate]);
                });
            }

            $report = $query->orderByDesc('total_amount')->get();

            return response()->json([
                'status' => true,
                'message' => 'Product wise sales report retrieved successfully',
                'data' => $report
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve product wise sales report',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function paymentHistoryByRole(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user->employee->designation->slug ?? null;
            $employeeId = $user->employee->id ?? null;

            $fromDate = $request->from_date;
            $toDate = $request->to_date;
            $filterEmployeeId = $request->employee_id;

            $allowedEmployeeIds = collect();

            if (in_array($designation, ['admin', 'super_admin', 'developer'])) {
                if ($filterEmployeeId) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                }
            } elseif ($designation === 'officer') {
                $allowedEmployeeIds = collect([$employeeId]);
            } elseif ($designation === 'manager') {
                $officerIds = DB::table('relations')->where('relation_id', $employeeId)->pluck('employee_id');
                $allEmployeeIds = $officerIds->push($employeeId);
                
                if ($filterEmployeeId && $allEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                } else {
                    $allowedEmployeeIds = $allEmployeeIds;
                }
            } elseif ($designation === 'rsm') {
                $managerIds = DB::table('relations')->where('relation_id', $employeeId)->pluck('employee_id');
                $officerIds = DB::table('relations')->whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds)->push($employeeId);

                if ($filterEmployeeId && $allEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                } else {
                    $allowedEmployeeIds = $allEmployeeIds;
                }
            } else {
                return response()->json([
                    'status' => true,
                    'message' => 'No data available for your role.',
                    'data' => []
                ]);
            }

            $query = Employee::select('employees.id', 'employees.employee_id', 'employees.name')
                ->join('payments', 'employees.id', '=', 'payments.employee_id')
                ->whereNotNull('payments.cust_id') // Customer payments collected by employees
                ->where('payments.status', 'approved')
                ->selectRaw('SUM(payments.amount) as total_amount')
                ->groupBy('employees.id', 'employees.employee_id', 'employees.name');

            // Apply employee filter
            if ($allowedEmployeeIds->isNotEmpty()) {
                $query->whereIn('payments.employee_id', $allowedEmployeeIds);
            } elseif (!in_array($designation, ['admin', 'super_admin', 'developer'])) {
                $query->whereRaw('1 = 0');
            }

            if ($fromDate && $toDate) {
                $query->whereBetween('payments.payment_date', [
                    Carbon::parse($fromDate)->startOfDay(),
                    Carbon::parse($toDate)->endOfDay()
                ]);
            } elseif ($request->days) {
                $query->whereBetween('payments.payment_date', [
                    Carbon::now()->subDays($request->days)->startOfDay(),
                    Carbon::now()->endOfDay()
                ]);
            }

            $report = $query->orderByDesc('total_amount')->get();

            return response()->json([
                'status' => true,
                'message' => 'Payment history retrieved successfully',
                'data' => $report
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve payment history',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Top selling product per month report 
     *
     * Query params:
     * - year: 2026 (defaults to current year)
     * - month: 1-12 (optional: filter to a single month)
     * - sort_by: 'quantity' (default) or 'amount'
     * - limit: default 5 (top 5 products per month)
     * - employee_id: optional filter by employee
     */
    public function topSellingProducts(Request $request)
    {
        try {
            $user = $request->user();
            $designation = null;
            if ($user && $user->employee && $user->employee->designation) {
                $designation = $user->employee->designation->slug;
            }

            $currentYear = (int) Carbon::now()->format('Y');
            $year = $request->filled('year') ? (int) $request->year : $currentYear;
            $month = $request->filled('month') ? (int) $request->month : null;
            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $sortBy = $request->input('sort_by', 'quantity') === 'amount' ? 'amount' : 'quantity';
            $limitPerMonth = $request->filled('limit') ? (int) $request->limit : 5;
            $filterEmployeeId = $request->employee_id;

            // -------------------------------------------------------------
            // Step 1: Role-based filtering (consistent with sales reports)
            // -------------------------------------------------------------
            $allowedEmployeeIds = collect();
            if ($user && $designation) {
                if (in_array($designation, ['admin', 'super_admin', 'developer'])) {
                    if ($filterEmployeeId) {
                        $allowedEmployeeIds = collect([$filterEmployeeId]);
                    }
                } elseif ($designation === 'officer') {
                    $allowedEmployeeIds = collect([$user->employee->id]);
                } elseif ($designation === 'manager') {
                    $officerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                    $allowedEmployeeIds = $officerIds->push($user->employee->id);
                    if ($filterEmployeeId && $allowedEmployeeIds->contains($filterEmployeeId)) {
                        $allowedEmployeeIds = collect([$filterEmployeeId]);
                    }
                } elseif ($designation === 'rsm') {
                    $managerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                    $officerIds = Relation::whereIn('relation_id', $managerIds)->pluck('employee_id');
                    $allEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);
                    if ($filterEmployeeId && $allEmployeeIds->contains($filterEmployeeId)) {
                        $allowedEmployeeIds = collect([$filterEmployeeId]);
                    } else {
                        $allowedEmployeeIds = $allEmployeeIds;
                    }
                }
            } elseif ($filterEmployeeId) {
                $allowedEmployeeIds = collect([$filterEmployeeId]);
            }

            // Available years for dropdown
            $yearsQuery = Invoice::selectRaw('DISTINCT SUBSTRING(sale_date, 1, 4) as sale_year')
                ->whereNotNull('sale_date')
                ->where('sale_date', '!=', '');
            if ($allowedEmployeeIds->isNotEmpty()) {
                $yearsQuery->whereIn('employee_id', $allowedEmployeeIds);
            }
            $availableYears = $yearsQuery->pluck('sale_year')
                ->filter(function ($y) {
                    return is_numeric($y) && (int) $y > 2000 && (int) $y < 2100;
                })
                ->map(fn($y) => (int) $y)
                ->sortDesc()
                ->values()
                ->toArray();

            if (!in_array($currentYear, $availableYears)) {
                array_unshift($availableYears, $currentYear);
                $availableYears = array_values(array_unique($availableYears));
                rsort($availableYears);
            }

            // Base query for invoice products aggregated by month and product
            $query = DB::table('invoice_products')
                ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
                ->join('products', 'invoice_products.product_id', '=', 'products.id')
                ->leftJoin('categories', 'products.cat_id', '=', 'categories.id')
                ->leftJoin('brands', 'products.brand_id', '=', 'brands.id')
                ->select(
                    DB::raw('SUBSTRING(invoices.sale_date, 1, 7) as month_key'),
                    DB::raw('CAST(SUBSTRING(invoices.sale_date, 1, 4) AS UNSIGNED) as sale_year'),
                    DB::raw('CAST(SUBSTRING(invoices.sale_date, 6, 2) AS UNSIGNED) as sale_month'),
                    'products.id as product_id',
                    'products.name as product_name',
                    'products.pack_size',
                    'products.image as product_image',
                    'categories.name as category_name',
                    'brands.name as brand_name',
                    DB::raw('COUNT(DISTINCT invoices.id) as total_invoices'),
                    DB::raw('CAST(SUM(invoice_products.quantity + COALESCE(invoice_products.bonus_qty, 0)) AS SIGNED) as total_quantity'),
                    DB::raw('CAST(SUM(invoice_products.quantity) AS SIGNED) as sold_quantity'),
                    DB::raw('CAST(SUM(COALESCE(invoice_products.bonus_qty, 0)) AS SIGNED) as bonus_quantity'),
                    DB::raw('ROUND(SUM(invoice_products.quantity * invoice_products.unit_price), 2) as total_item_amount'),
                    DB::raw('
                        ROUND(
                            SUM(
                                (
                                    (invoice_products.quantity * invoice_products.unit_price)
                                    / (invoices.total_price + 1e-9)
                                ) * invoices.grand_total
                            ), 2
                        ) as total_amount
                    ')
                )
                ->whereNotNull('invoices.sale_date');

            $hasDateRange = !empty($fromDate) && !empty($toDate);

            if ($hasDateRange) {
                $from = Carbon::parse($fromDate)->format('Y-m-d');
                $to = Carbon::parse($toDate)->format('Y-m-d');

                $rangeQuery = DB::table('invoice_products')
                    ->join('invoices', 'invoice_products.invoice_id', '=', 'invoices.id')
                    ->join('products', 'invoice_products.product_id', '=', 'products.id')
                    ->leftJoin('categories', 'products.cat_id', '=', 'categories.id')
                    ->leftJoin('brands', 'products.brand_id', '=', 'brands.id')
                    ->select(
                        'products.id as product_id',
                        'products.name as product_name',
                        'products.pack_size',
                        'products.image as product_image',
                        'categories.name as category_name',
                        'brands.name as brand_name',
                        DB::raw('COUNT(DISTINCT invoices.id) as total_invoices'),
                        DB::raw('CAST(SUM(invoice_products.quantity + COALESCE(invoice_products.bonus_qty, 0)) AS SIGNED) as total_quantity'),
                        DB::raw('CAST(SUM(invoice_products.quantity) AS SIGNED) as sold_quantity'),
                        DB::raw('CAST(SUM(COALESCE(invoice_products.bonus_qty, 0)) AS SIGNED) as bonus_quantity'),
                        DB::raw('ROUND(SUM(invoice_products.quantity * invoice_products.unit_price), 2) as total_item_amount'),
                        DB::raw('
                            ROUND(
                                SUM(
                                    (
                                        (invoice_products.quantity * invoice_products.unit_price)
                                        / (invoices.total_price + 1e-9)
                                    ) * invoices.grand_total
                                ), 2
                            ) as total_amount
                        ')
                    )
                    ->whereNotNull('invoices.sale_date')
                    ->where(function ($q) use ($from, $to) {
                        $q->whereBetween('invoices.sale_date', [$from, $to . ' 23:59:59'])
                          ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$from, $to]);
                    });

                if ($allowedEmployeeIds->isNotEmpty()) {
                    $rangeQuery->whereIn('invoices.employee_id', $allowedEmployeeIds);
                }

                $rangeQuery->groupBy(
                    'products.id',
                    'products.name',
                    'products.pack_size',
                    'products.image',
                    'categories.name',
                    'brands.name'
                );

                $rawResults = $rangeQuery->get();

                if ($sortBy === 'amount') {
                    $sorted = $rawResults->sort(function ($a, $b) {
                        if ($a->total_amount == $b->total_amount) {
                            return $b->total_quantity <=> $a->total_quantity;
                        }
                        return $b->total_amount <=> $a->total_amount;
                    })->values();
                } else {
                    $sorted = $rawResults->sort(function ($a, $b) {
                        if ($a->total_quantity == $b->total_quantity) {
                            return $b->total_amount <=> $a->total_amount;
                        }
                        return $b->total_quantity <=> $a->total_quantity;
                    })->values();
                }

                $periodText = "{$from} to {$to}";
                $rankedProducts = $sorted->map(function ($item, $idx) use ($periodText) {
                    return [
                        'rank' => $idx + 1,
                        'period' => $periodText,
                        'month_name' => $periodText,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'pack_size' => $item->pack_size,
                        'product_image' => $item->product_image,
                        'category_name' => $item->category_name,
                        'brand_name' => $item->brand_name,
                        'total_invoices' => (int) $item->total_invoices,
                        'total_quantity' => (int) $item->total_quantity,
                        'sold_quantity' => (int) $item->sold_quantity,
                        'bonus_quantity' => (int) $item->bonus_quantity,
                        'total_amount' => (float) $item->total_amount,
                        'total_item_amount' => (float) $item->total_item_amount,
                    ];
                });

                $topProduct = $rankedProducts->first();
                $totalRangeSales = round($rankedProducts->sum('total_amount'), 2);
                $totalRangeQuantity = (int) $rankedProducts->sum('total_quantity');

                $rangeInvoicesQuery = DB::table('invoices')
                    ->whereNotNull('sale_date')
                    ->where(function ($q) use ($from, $to) {
                        $q->whereBetween('sale_date', [$from, $to . ' 23:59:59'])
                          ->orWhereRaw('DATE(sale_date) BETWEEN ? AND ?', [$from, $to]);
                    });
                if ($allowedEmployeeIds->isNotEmpty()) {
                    $rangeInvoicesQuery->whereIn('employee_id', $allowedEmployeeIds);
                }
                $totalRangeInvoices = (int) $rangeInvoicesQuery->count();

                $topProductsList = $rankedProducts->take($limitPerMonth)->values()->all();
                $allProductsList = $rankedProducts->values()->all();

                return response()->json([
                    'status' => true,
                    'message' => 'Top selling products retrieved successfully',
                    'data' => [
                        'year' => $year,
                        'month' => $month,
                        'from_date' => $fromDate,
                        'to_date' => $toDate,
                        'is_custom_date' => true,
                        'sort_by' => $sortBy,
                        'available_years' => $availableYears,
                        'current_month_top' => $topProduct,
                        'top_product' => $topProduct,
                        'top_products' => $topProductsList,
                        'all_products' => $allProductsList,
                        'total_sales' => $totalRangeSales,
                        'total_quantity' => $totalRangeQuantity,
                        'total_invoices' => $totalRangeInvoices,
                        'monthly_data' => [
                            [
                                'month_key' => 'custom_range',
                                'month_number' => 0,
                                'month_name' => $periodText,
                                'year' => null,
                                'has_sales' => $rankedProducts->isNotEmpty(),
                                'top_product' => $topProduct,
                                'top_products' => $topProductsList,
                                'all_products' => $allProductsList,
                                'total_month_sales' => $totalRangeSales,
                                'total_month_quantity' => $totalRangeQuantity,
                                'total_month_invoices' => $totalRangeInvoices,
                            ]
                        ],
                        'overall_top_products' => $topProductsList,
                    ]
                ]);
            }

            $query->where('invoices.sale_date', 'LIKE', "{$year}-%");
            if ($month) {
                $monthStr = sprintf('%02d', $month);
                $query->where('invoices.sale_date', 'LIKE', "{$year}-{$monthStr}%");
            }

            if ($allowedEmployeeIds->isNotEmpty()) {
                $query->whereIn('invoices.employee_id', $allowedEmployeeIds);
            }

            $query->groupBy(
                DB::raw('SUBSTRING(invoices.sale_date, 1, 7)'),
                DB::raw('CAST(SUBSTRING(invoices.sale_date, 1, 4) AS UNSIGNED)'),
                DB::raw('CAST(SUBSTRING(invoices.sale_date, 6, 2) AS UNSIGNED)'),
                'products.id',
                'products.name',
                'products.pack_size',
                'products.image',
                'categories.name',
                'brands.name'
            );

            $rawResults = $query->get();

            // Group by month_key (e.g., '2026-01', '2026-02', etc.)
            $groupedByMonth = $rawResults->groupBy('month_key');

            $monthNames = [
                1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
                5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
                9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
            ];

            $months = $month ? [$month] : range(1, 12);
            $periodsToProcess = [];
            foreach ($months as $m) {
                $periodsToProcess[] = [
                    'year' => $year,
                    'month' => $m,
                    'key' => sprintf('%04d-%02d', $year, $m),
                ];
            }

            $monthlyData = [];

            // Compute overall annual ranking
            $overallProducts = $rawResults->groupBy('product_id')->map(function ($items) {
                $first = $items->first();
                return [
                    'product_id' => $first->product_id,
                    'product_name' => $first->product_name,
                    'pack_size' => $first->pack_size,
                    'product_image' => $first->product_image,
                    'category_name' => $first->category_name,
                    'brand_name' => $first->brand_name,
                    'total_invoices' => (int) $items->sum('total_invoices'),
                    'total_quantity' => (int) $items->sum('total_quantity'),
                    'sold_quantity' => (int) $items->sum('sold_quantity'),
                    'bonus_quantity' => (int) $items->sum('bonus_quantity'),
                    'total_amount' => round($items->sum('total_amount'), 2),
                    'total_item_amount' => round($items->sum('total_item_amount'), 2),
                ];
            })->values();

            if ($sortBy === 'amount') {
                $overallTopProducts = $overallProducts->sortByDesc('total_amount')->values()->take(10)->all();
            } else {
                $overallTopProducts = $overallProducts->sortByDesc('total_quantity')->values()->take(10)->all();
            }

            foreach ($periodsToProcess as $period) {
                $pYear = $period['year'];
                $pMonth = $period['month'];
                $monthKey = $period['key'];
                $monthName = $monthNames[$pMonth];
                $items = $groupedByMonth->get($monthKey, collect());

                if ($items->isNotEmpty()) {
                    if ($sortBy === 'amount') {
                        $sorted = $items->sort(function ($a, $b) {
                            if ($a->total_amount == $b->total_amount) {
                                return $b->total_quantity <=> $a->total_quantity;
                            }
                            return $b->total_amount <=> $a->total_amount;
                        })->values();
                    } else {
                        $sorted = $items->sort(function ($a, $b) {
                            if ($a->total_quantity == $b->total_quantity) {
                                return $b->total_amount <=> $a->total_amount;
                            }
                            return $b->total_quantity <=> $a->total_quantity;
                        })->values();
                    }

                    $rankedItems = $sorted->map(function ($item, $idx) use ($monthName, $pYear) {
                        return [
                            'rank' => $idx + 1,
                            'month_name' => $monthName,
                            'year' => $pYear,
                            'month_key' => $item->month_key,
                            'product_id' => $item->product_id,
                            'product_name' => $item->product_name,
                            'pack_size' => $item->pack_size,
                            'product_image' => $item->product_image,
                            'category_name' => $item->category_name,
                            'brand_name' => $item->brand_name,
                            'total_invoices' => (int) $item->total_invoices,
                            'total_quantity' => (int) $item->total_quantity,
                            'sold_quantity' => (int) $item->sold_quantity,
                            'bonus_quantity' => (int) $item->bonus_quantity,
                            'total_amount' => (float) $item->total_amount,
                            'total_item_amount' => (float) $item->total_item_amount,
                        ];
                    });

                    $topProduct = $rankedItems->first();
                    $totalMonthSales = round($rankedItems->sum('total_amount'), 2);
                    $totalMonthQuantity = (int) $rankedItems->sum('total_quantity');
                    $totalMonthInvoices = (int) $items->sum('total_invoices');

                    $monthlyData[] = [
                        'month_key' => $monthKey,
                        'month_number' => $pMonth,
                        'month_name' => $monthName,
                        'year' => $pYear,
                        'has_sales' => true,
                        'top_product' => $topProduct,
                        'top_products' => $rankedItems->take($limitPerMonth)->values()->all(),
                        'all_products' => $rankedItems->values()->all(),
                        'total_month_sales' => $totalMonthSales,
                        'total_month_quantity' => $totalMonthQuantity,
                        'total_month_invoices' => $totalMonthInvoices,
                    ];
                } else {
                    $monthlyData[] = [
                        'month_key' => $monthKey,
                        'month_number' => $pMonth,
                        'month_name' => $monthName,
                        'year' => $pYear,
                        'has_sales' => false,
                        'top_product' => null,
                        'top_products' => [],
                        'all_products' => [],
                        'total_month_sales' => 0,
                        'total_month_quantity' => 0,
                        'total_month_invoices' => 0,
                    ];
                }
            }

            // Current month data (for dashboard at-a-glance banner)
            $currentMonthKey = Carbon::now()->format('Y-m');
            $currentMonthData = collect($monthlyData)->firstWhere('month_key', $currentMonthKey);
            if (!$currentMonthData) {
                $currentMonthData = collect($monthlyData)->firstWhere('has_sales', true) ?: ($monthlyData[0] ?? null);
            }

            return response()->json([
                'status' => true,
                'message' => 'Top selling products retrieved successfully',
                'data' => [
                    'year' => $year,
                    'month' => $month,
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'sort_by' => $sortBy,
                    'available_years' => $availableYears,
                    'current_month_top' => $currentMonthData ? $currentMonthData['top_product'] : null,
                    'current_month_summary' => $currentMonthData,
                    'monthly_data' => $monthlyData,
                    'overall_top_products' => $overallTopProducts
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve top selling products',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cash and Credit Sales Report (Single Page Comprehensive Report)
     */
    public function cashCreditSalesReport(Request $request)
    {
        try {
            $user = $request->user();
            $designation = $user && $user->employee && $user->employee->designation ? $user->employee->designation->slug : 'admin';

            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $filterEmployeeId = $request->input('employee_id');
            $filterCustomerId = $request->input('customer_id');
            $saleType = strtolower($request->input('sale_type', 'all')); // 'all' | 'cash' | 'credit'

            // Step 1: Role-based employee restrictions
            $allowedEmployeeIds = collect();
            if (in_array($designation, ['admin', 'super_admin', 'developer'])) {
                if ($filterEmployeeId) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                }
            } elseif ($designation === 'officer') {
                $allowedEmployeeIds = collect([$user->employee->id]);
            } elseif ($designation === 'manager') {
                $officerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $allowedEmployeeIds = $officerIds->push($user->employee->id);
                if ($filterEmployeeId && $allowedEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                }
            } elseif ($designation === 'rsm') {
                $managerIds = Relation::where('relation_id', $user->employee->id)->pluck('employee_id');
                $officerIds = Relation::whereIn('relation_id', $managerIds)->pluck('employee_id');
                $allEmployeeIds = $managerIds->merge($officerIds)->push($user->employee->id);
                if ($filterEmployeeId && $allEmployeeIds->contains($filterEmployeeId)) {
                    $allowedEmployeeIds = collect([$filterEmployeeId]);
                } else {
                    $allowedEmployeeIds = $allEmployeeIds;
                }
            } else {
                return response()->json([
                    'status' => true,
                    'message' => 'No sales data available for your role.',
                    'data' => [
                        'summary' => [
                            'total_sales' => 0,
                            'total_invoices' => 0,
                            'cash_sales' => 0,
                            'cash_invoices' => 0,
                            'cash_percentage' => 0,
                            'credit_sales' => 0,
                            'credit_invoices' => 0,
                            'credit_percentage' => 0,
                            'total_paid' => 0,
                            'total_due' => 0,
                        ],
                        'invoices' => []
                    ]
                ]);
            }

            // Step 2: Base Query for KPI Summary (Independent of current tab sale_type filter)
            $baseQuery = Invoice::query();
            if ($allowedEmployeeIds->isNotEmpty()) {
                $baseQuery->whereIn('invoices.employee_id', $allowedEmployeeIds);
            }
            if ($filterCustomerId) {
                $baseQuery->where('invoices.cust_id', $filterCustomerId);
            }
            if ($fromDate && $toDate) {
                $baseQuery->whereBetween('invoices.sale_date', [
                    Carbon::parse($fromDate)->startOfDay(),
                    Carbon::parse($toDate)->endOfDay()
                ]);
            }

            // Cloned queries for summary calculations
            $totalInvoicesCount = (clone $baseQuery)->count();
            $totalSalesAmount = (float) ((clone $baseQuery)->sum('grand_total') ?? 0);
            $totalPaidAmount = (float) ((clone $baseQuery)->sum('paid') ?? 0);
            $totalDueAmount = (float) ((clone $baseQuery)->sum('due') ?? 0);

            $cashInvoicesCount = (clone $baseQuery)->where('sale_type', 'cash')->count();
            $cashSalesAmount = (float) ((clone $baseQuery)->where('sale_type', 'cash')->sum('grand_total') ?? 0);

            $creditInvoicesCount = (clone $baseQuery)->where('sale_type', 'credit')->count();
            $creditSalesAmount = (float) ((clone $baseQuery)->where('sale_type', 'credit')->sum('grand_total') ?? 0);

            $cashPercentage = $totalSalesAmount > 0 ? round(($cashSalesAmount / $totalSalesAmount) * 100, 1) : 0;
            $creditPercentage = $totalSalesAmount > 0 ? round(($creditSalesAmount / $totalSalesAmount) * 100, 1) : 0;

            // Step 3: Fetch Detailed Invoices
            $invoicesQuery = clone $baseQuery;
            if ($saleType === 'cash') {
                $invoicesQuery->where('invoices.sale_type', 'cash');
            } elseif ($saleType === 'credit') {
                $invoicesQuery->where('invoices.sale_type', 'credit');
            }

            $invoices = $invoicesQuery
                ->with([
                    'customer:id,customer_name,phone,address',
                    'employee:id,name,employee_id',
                    'products.product:id,name,pack_size'
                ])
                ->orderByDesc('sale_date')
                ->orderByDesc('id')
                ->get();

            $formattedInvoices = $invoices->map(function ($inv) {
                return [
                    'id' => $inv->id,
                    'invoice_id' => $inv->invoiceId ?? ('INV-' . $inv->id),
                    'sale_date' => $inv->sale_date,
                    'sale_type' => $inv->sale_type ? strtolower($inv->sale_type) : 'cash',
                    'customer_id' => $inv->cust_id,
                    'customer_name' => $inv->customer->customer_name ?? 'N/A',
                    'customer_phone' => $inv->customer->phone ?? '',
                    'customer_address' => $inv->customer->address ?? '',
                    'employee_id' => $inv->employee_id,
                    'employee_name' => $inv->employee->name ?? 'N/A',
                    'total_item' => $inv->total_item,
                    'total_price' => (float) $inv->total_price,
                    'discount' => (float) $inv->discount,
                    'less' => (float) $inv->less,
                    'grand_total' => (float) $inv->grand_total,
                    'paid' => (float) $inv->paid,
                    'due' => (float) $inv->due,
                    'offer' => $inv->offer,
                    'is_printed' => (int) $inv->is_printed,
                    'products' => $inv->products->map(function ($item) {
                        return [
                            'product_name' => $item->product->name ?? 'N/A',
                            'pack_size' => $item->product->pack_size ?? '',
                            'quantity' => (int) $item->quantity,
                            'bonus_qty' => (int) $item->bonus_qty,
                            'unit_price' => (float) $item->unit_price,
                            'total_price' => (float) ($item->quantity * $item->unit_price)
                        ];
                    })
                ];
            });

            return response()->json([
                'status' => true,
                'message' => 'Cash and Credit sales report retrieved successfully',
                'data' => [
                    'summary' => [
                        'total_sales' => $totalSalesAmount,
                        'total_invoices' => $totalInvoicesCount,
                        'cash_sales' => $cashSalesAmount,
                        'cash_invoices' => $cashInvoicesCount,
                        'cash_percentage' => $cashPercentage,
                        'credit_sales' => $creditSalesAmount,
                        'credit_invoices' => $creditInvoicesCount,
                        'credit_percentage' => $creditPercentage,
                        'total_paid' => $totalPaidAmount,
                        'total_due' => $totalDueAmount,
                    ],
                    'invoices' => $formattedInvoices
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve cash and credit sales report',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Expand an employee ID to include subordinate team IDs when the employee is a manager or RSM.
     */
    private function expandEmployeeHierarchyIds(int $employeeId, ?string $designationSlug = null)
    {
        if ($designationSlug === null) {
            $target = Employee::with('designation:id,slug')->find($employeeId);
            if (!$target) {
                return collect([$employeeId]);
            }
            $designationSlug = $target->designation->slug ?? null;
        }

        if ($designationSlug === 'manager') {
            $officerIds = Relation::where('relation_id', $employeeId)->pluck('employee_id');

            return $officerIds->push($employeeId)->map(fn ($id) => (int) $id)->unique()->values();
        }

        if ($designationSlug === 'rsm') {
            $managerIds = Relation::where('relation_id', $employeeId)->pluck('employee_id');
            $officerIds = $managerIds->isNotEmpty()
                ? Relation::whereIn('relation_id', $managerIds)->pluck('employee_id')
                : collect();

            return $managerIds->merge($officerIds)->push($employeeId)->map(fn ($id) => (int) $id)->unique()->values();
        }

        return collect([$employeeId]);
    }

    /**
     * Resolve employee IDs visible to the authenticated user based on designation hierarchy.
     */
    private function resolveScopedEmployeeIds($user, $filterEmployeeId = null): array
    {
        $designation = $user && $user->employee && $user->employee->designation
            ? $user->employee->designation->slug
            : 'admin';

        if (in_array($designation, ['admin', 'super_admin', 'developer'], true)) {
            if ($filterEmployeeId) {
                return [
                    'restricted' => true,
                    'denied' => false,
                    'ids' => $this->expandEmployeeHierarchyIds((int) $filterEmployeeId),
                ];
            }

            return ['restricted' => false, 'denied' => false, 'ids' => collect()];
        }

        if (!$user || !$user->employee) {
            return ['restricted' => true, 'denied' => true, 'ids' => collect()];
        }

        $ownEmployeeId = (int) $user->employee->id;

        if ($designation === 'officer') {
            $allowed = collect([$ownEmployeeId]);
        } elseif (in_array($designation, ['manager', 'rsm'], true)) {
            $allowed = $this->expandEmployeeHierarchyIds($ownEmployeeId, $designation);
        } else {
            return ['restricted' => true, 'denied' => true, 'ids' => collect()];
        }

        if ($filterEmployeeId) {
            $targetId = (int) $filterEmployeeId;
            if (!$allowed->contains($targetId)) {
                return ['restricted' => true, 'denied' => true, 'ids' => collect()];
            }

            $expanded = $this->expandEmployeeHierarchyIds($targetId)->intersect($allowed)->values();

            return ['restricted' => true, 'denied' => false, 'ids' => $expanded];
        }

        return ['restricted' => true, 'denied' => false, 'ids' => $allowed];
    }

    /**
     * Date-wise Total Sales, Cash Sales, Credit Sales & Employee-wise Breakdown.
     */
    public function employeeSalesSummary(Request $request)
    {
        try {
            $allTime = $request->boolean('all_time');
            $fromDateInput = $request->input('from_date');
            $toDateInput = $request->input('to_date');
            $filterEmployeeId = $request->input('employee_id');
            $includeInvoices = $request->boolean('include_invoices');

            $from = null;
            $to = null;
            if (!$allTime) {
                if (!$fromDateInput && !$toDateInput) {
                    $from = Carbon::today()->format('Y-m-d');
                    $to = $from;
                } else {
                    $from = Carbon::parse($fromDateInput ?: $toDateInput)->format('Y-m-d');
                    $to = Carbon::parse($toDateInput ?: $fromDateInput)->format('Y-m-d');
                    if ($from > $to) {
                        [$from, $to] = [$to, $from];
                    }
                }
            }

            $scope = $this->resolveScopedEmployeeIds($request->user(), $filterEmployeeId);
            if ($scope['denied']) {
                return response()->json([
                    'status' => true,
                    'message' => 'No sales data available for your role.',
                    'data' => [
                        'summary' => [
                            'from_date' => $from,
                            'to_date' => $to,
                            'total_sales' => 0.0,
                            'cash_sales' => 0.0,
                            'credit_sales' => 0.0,
                            'total_invoices' => 0,
                            'cash_invoices' => 0,
                            'credit_invoices' => 0,
                            'cash_percentage' => 0.0,
                            'credit_percentage' => 0.0,
                            'active_selling_employees' => 0,
                        ],
                        'employees' => [],
                        'invoices' => [],
                    ],
                ]);
            }

            $invoiceBaseQuery = Invoice::query();
            if ($scope['restricted']) {
                $invoiceBaseQuery->whereIn('invoices.employee_id', $scope['ids']);
            }
            if ($from && $to) {
                $invoiceBaseQuery->where(function ($q) use ($from, $to) {
                    $q->whereBetween('invoices.sale_date', [$from, $to])
                        ->orWhereRaw('DATE(invoices.sale_date) BETWEEN ? AND ?', [$from, $to]);
                });
            }

            $salesByEmployee = (clone $invoiceBaseQuery)
                ->select(
                    'invoices.employee_id',
                    DB::raw("SUM(CASE WHEN LOWER(invoices.sale_type) = 'cash' THEN invoices.grand_total ELSE 0 END) as cash_sales"),
                    DB::raw("SUM(CASE WHEN LOWER(invoices.sale_type) = 'credit' THEN invoices.grand_total ELSE 0 END) as credit_sales"),
                    DB::raw('SUM(invoices.grand_total) as total_sales'),
                    DB::raw("SUM(CASE WHEN LOWER(invoices.sale_type) = 'cash' THEN 1 ELSE 0 END) as cash_invoices"),
                    DB::raw("SUM(CASE WHEN LOWER(invoices.sale_type) = 'credit' THEN 1 ELSE 0 END) as credit_invoices"),
                    DB::raw('COUNT(*) as total_invoices')
                )
                ->groupBy('invoices.employee_id')
                ->get()
                ->keyBy('employee_id');

            $sellingEmployeeIds = $salesByEmployee->keys()->filter()->values();

            $employeesQuery = Employee::with('designation:id,name,slug')
                ->where(function ($q) use ($sellingEmployeeIds) {
                    $q->where('status', 'active');
                    if ($sellingEmployeeIds->isNotEmpty()) {
                        $q->orWhereIn('id', $sellingEmployeeIds);
                    }
                });

            if ($scope['restricted']) {
                $employeesQuery->whereIn('id', $scope['ids']);
            }

            $employees = $employeesQuery->get();

            $employeeRows = $employees->map(function ($emp) use ($salesByEmployee) {
                $row = $salesByEmployee->get($emp->id);
                $cashSales = round((float) ($row->cash_sales ?? 0), 2);
                $creditSales = round((float) ($row->credit_sales ?? 0), 2);
                $totalSales = round((float) ($row->total_sales ?? 0), 2);

                return [
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_id ?? '',
                    'employee_name' => $emp->name,
                    'designation' => $emp->designation->name ?? '',
                    'territory' => $emp->territory ?? '',
                    'phone' => $emp->phone ?? '',
                    'status' => $emp->status,
                    'cash_sales' => $cashSales,
                    'credit_sales' => $creditSales,
                    'total_sales' => $totalSales,
                    'cash_invoices' => (int) ($row->cash_invoices ?? 0),
                    'credit_invoices' => (int) ($row->credit_invoices ?? 0),
                    'total_invoices' => (int) ($row->total_invoices ?? 0),
                ];
            })
            ->sort(function ($a, $b) {
                if ($a['total_sales'] !== $b['total_sales']) {
                    return $b['total_sales'] <=> $a['total_sales'];
                }

                return strcmp($a['employee_name'], $b['employee_name']);
            })
            ->values();

            $totalSales = round((float) $employeeRows->sum('total_sales'), 2);
            $cashSales = round((float) $employeeRows->sum('cash_sales'), 2);
            $creditSales = round((float) $employeeRows->sum('credit_sales'), 2);
            $totalInvoices = (int) $employeeRows->sum('total_invoices');
            $cashInvoices = (int) $employeeRows->sum('cash_invoices');
            $creditInvoices = (int) $employeeRows->sum('credit_invoices');

            $cashPercentage = $totalSales > 0 ? round(($cashSales / $totalSales) * 100, 1) : 0.0;
            $creditPercentage = $totalSales > 0 ? round(($creditSales / $totalSales) * 100, 1) : 0.0;
            $activeSellingEmployees = $employeeRows->where('total_sales', '>', 0)->count();

            $formattedInvoices = [];
            if ($includeInvoices) {
                $formattedInvoices = (clone $invoiceBaseQuery)
                    ->with(['customer:id,customer_name,phone', 'employee:id,name,employee_id'])
                    ->orderByDesc('sale_date')
                    ->orderByDesc('id')
                    ->get()
                    ->map(function ($inv) {
                        return [
                            'id' => $inv->id,
                            'invoice_id' => $inv->invoiceId ?? ('INV-' . $inv->id),
                            'sale_date' => $inv->sale_date,
                            'sale_type' => $inv->sale_type ? strtolower($inv->sale_type) : 'cash',
                            'customer_name' => $inv->customer->customer_name ?? 'N/A',
                            'customer_phone' => $inv->customer->phone ?? '',
                            'employee_id' => $inv->employee_id,
                            'employee_name' => $inv->employee->name ?? 'N/A',
                            'total_item' => (int) $inv->total_item,
                            'grand_total' => (float) $inv->grand_total,
                            'paid' => (float) $inv->paid,
                            'due' => (float) $inv->due,
                        ];
                    })
                    ->values();
            }

            return response()->json([
                'status' => true,
                'message' => 'Employee sales summary retrieved successfully',
                'data' => [
                    'summary' => [
                        'from_date' => $from,
                        'to_date' => $to,
                        'total_sales' => $totalSales,
                        'cash_sales' => $cashSales,
                        'credit_sales' => $creditSales,
                        'total_invoices' => $totalInvoices,
                        'cash_invoices' => $cashInvoices,
                        'credit_invoices' => $creditInvoices,
                        'cash_percentage' => $cashPercentage,
                        'credit_percentage' => $creditPercentage,
                        'active_selling_employees' => $activeSellingEmployees,
                    ],
                    'employees' => $employeeRows,
                    'invoices' => $formattedInvoices,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve employee sales summary',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
