<?php

use App\Services\Settings\ChangeLog;

return [
    'default_mode' => env('PAGINATION_DEFAULT_MODE', 'auto'),
    'default_limit' => 50,
    'max_limit' => 200,
    'cursor_threshold' => 50000,
    'max_offset' => 50000,

    'resources' => [
        // Standard lists use page numbers for small datasets and cursors above the shared threshold.
        'products' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'barcode', 'sku', 'selling_price', 'created_at'],
            'groupable_columns' => [
                'active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
                'brand' => ['column' => 'brand_id', 'join' => ['table' => 'brands', 'foreign' => 'brand_id', 'local' => 'id'], 'label_from' => 'brands.name'],
                'productGroup' => ['column' => 'category_id', 'join' => ['table' => 'categories', 'foreign' => 'category_id', 'local' => 'id'], 'label_from' => 'categories.name'],
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
                'hsn' => ['column' => 'hsn_code'],
                'type' => ['column' => 'type'],
                'uom' => ['column' => 'unit'],
                'section' => ['column' => 'section'],
                'sellingMode' => ['column' => 'selling_mode'],
                'barcodeMode' => ['column' => 'barcode_mode'],
                'barcodeSource' => ['column' => 'barcode_source'],
                'discountMode' => ['column' => 'discount_mode'],
                'purchasePlanMode' => ['column' => 'purchase_plan_mode'],
                'expectedGender' => ['column' => 'expected_gender'],
                'dumping' => ['column' => 'dumping', 'labels' => ['No', 'Yes']],
                'cess' => ['column' => 'cess', 'labels' => ['No', 'Yes']],
                'dailyPrice' => ['column' => 'daily_price', 'labels' => ['No', 'Yes']],
                'isCore' => ['column' => 'is_core', 'labels' => ['No', 'Yes']],
                'excludeReward' => ['column' => 'exclude_reward', 'labels' => ['No', 'Yes']],
                'autoPo' => ['column' => 'auto_po', 'labels' => ['No', 'Yes']],
                'createdBy' => ['column' => 'created_by'],
                'updatedBy' => ['column' => 'updated_by'],
            ],
        ],
        'customers' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'email', 'created_at'],
            'groupable_columns' => [
                'customerType' => ['column' => 'customer_type'],
                'gender' => ['column' => 'gender'],
                'supplyType' => ['column' => 'supply_type'],
                // Kept as the number of a Configuration entry; a typed city is its own name.
                'customerCategory' => ['column' => 'customer_category_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'customer_category_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'city' => ['column' => 'city', 'join' => ['table' => 'system_configurations', 'foreign' => 'city', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'district' => ['column' => 'district_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'district_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'state' => ['column' => 'state_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'state_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'country' => ['column' => 'country_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'country_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'registeringAt' => ['column' => 'registering_at_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'registering_at_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
            ],
        ],
        'suppliers' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'email', 'created_at'],
            // is_active isn't groupable here: SupplierController::index() only ever lists
            // active suppliers (hardcoded where('is_active', true)), so grouping by it would
            // always resolve to a single all-true bucket.
            'groupable_columns' => [
                'city_id' => ['column' => 'city', 'join' => ['table' => 'system_configurations', 'foreign' => 'city', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'state_id' => ['column' => 'state', 'join' => ['table' => 'system_configurations', 'foreign' => 'state', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
            ],
        ],
        'employees' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'created_at'],
            'groupable_columns' => [
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
                'name' => ['column' => 'name'],
                'department_id' => ['column' => 'department_id', 'join' => ['table' => 'hr_departments', 'foreign' => 'department_id', 'local' => 'id'], 'label_from' => 'hr_departments.name'],
            ],
        ],
        'brands' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'created_at'],
            'groupable_columns' => [
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
            ],
        ],
        'categories' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'created_at'],
        ],
        'taxes' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'rate', 'created_at'],
            'groupable_columns' => [
                'taxType' => ['column' => 'type'],
                'name' => ['column' => 'name'],
                'taxCode' => ['column' => 'code'],
            ],
        ],
        'agents' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'email', 'created_at'],
            'groupable_columns' => [
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
                'name' => ['column' => 'name'],
            ],
        ],
        'transports' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'vehicle_no', 'created_at'],
            'groupable_columns' => [
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
                'name' => ['column' => 'name'],
                'contact_person' => ['column' => 'contact_person'],
            ],
        ],
        // Lists with no pagination settings of their own -- these entries exist only for Group By.
        'configurations' => [
            'groupable_columns' => [
                'name' => ['column' => 'value'],
                'code' => ['column' => 'code'],
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
            ],
        ],
        'size_groups' => [
            'groupable_columns' => [
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
            ],
        ],
        'hr_configurations' => [
            'groupable_columns' => [
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
                'is_active' => ['column' => 'is_active', 'labels' => ['No', 'Yes']],
            ],
        ],
        'sizes' => [
            'mode' => 'auto',
            'default_sort' => 'sort_order',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'sort_order', 'created_at'],
            'groupable_columns' => [
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
            ],
        ],
        'attribute_values' => [
            'mode' => 'auto',
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'value', 'code', 'sort_order', 'created_at'],
            'groupable_columns' => [
                'name' => ['column' => 'name'],
                'code' => ['column' => 'code'],
            ],
        ],
        'users' => [
            'mode' => 'auto',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'username', 'email', 'created_at'],
            'groupable_columns' => [
                'name' => ['column' => 'name'],
                'mobile_access' => ['column' => 'mobile_access', 'labels' => ['No', 'Yes']],
                'company' => ['column' => 'store_id', 'join' => ['table' => 'stores', 'foreign' => 'store_id', 'local' => 'id'], 'label_from' => 'stores.name'],
            ],
        ],
        // offset, not cursor: the controller's fixed "unread first, then newest" sort uses
        // orderByRaw('read_at IS NOT NULL'), which cursorPaginate() can't encode into a keyset
        // WHERE clause (it needs real column names, not an arbitrary SQL expression).
        'notifications' => [
            'mode' => 'offset',
            'supports_cursor' => false,
            'default_limit' => 20,
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
        ],

        // High-Volume Transactions & Logs (Cursor Keyset UX)
        'pos_sales' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'sale_date', 'invoice_no', 'grand_total', 'created_at'],
            'groupable_columns' => [
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
                'user_name' => ['column' => 'user_id', 'join' => ['table' => 'users', 'foreign' => 'user_id', 'local' => 'id'], 'label_from' => 'users.name'],
                'counter_name' => ['column' => 'counter_name'],
                'status' => ['column' => 'status'],
                'payment_mode' => ['column' => 'payment_mode'],
            ],
            // Used by GroupAggregationService::crossTab() -- see that file for why
            // measures/pivotable_columns are separate, smaller-cardinality config
            // blocks rather than reusing groupable_columns above.
            'measures' => [
                'revenue' => ['column' => 'grand_total', 'agg' => 'SUM', 'label' => 'Revenue'],
                'qty' => ['column' => 'total_qty', 'agg' => 'SUM', 'label' => 'Qty'],
                'bills' => ['column' => 'id', 'agg' => 'COUNT', 'label' => 'Bills'],
            ],
            'pivotable_columns' => [
                'store' => ['column' => 'store_id', 'join' => ['table' => 'stores', 'foreign' => 'store_id', 'local' => 'id'], 'label_from' => 'stores.name'],
                'month' => ['column' => 'sale_date', 'business_month' => true],
                'payment_mode' => ['column' => 'payment_mode'],
            ],
        ],
        'pos_old_sales' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'sale_date', 'invoice_no', 'created_at'],
            // Same underlying pos_sales table as 'pos_sales' above -- same columns available.
            'groupable_columns' => [
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
                'user_name' => ['column' => 'user_id', 'join' => ['table' => 'users', 'foreign' => 'user_id', 'local' => 'id'], 'label_from' => 'users.name'],
            ],
        ],
        'pos_returns' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'return_date', 'return_no', 'total_refund', 'created_at'],
            'groupable_columns' => [
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
                // pos_returns has no user_id column -- "User" in the UI is the creator, tracked via created_by.
                'user_name' => ['column' => 'created_by', 'join' => ['table' => 'users', 'foreign' => 'created_by', 'local' => 'id'], 'label_from' => 'users.name'],
            ],
        ],
        'direct_purchases' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'purchase_date', 'purchase_no', 'invoice_no', 'total_amount', 'created_at'],
            // company_name/supplier_name/transport_name are denormalized directly onto this table
            // (unlike most other resources), so no join is needed for these.
            'groupable_columns' => [
                'company' => ['column' => 'company_name'],
                'supplier' => ['column' => 'supplier_name'],
                // The status the list shows. `status` itself is COMPLETED on every purchase.
                'status' => ['column' => 'invoice_workflow_status', 'labels' => ['invoice_completed' => 'Invoice Completed', 'temporary' => 'Temporary', 'invoice_progress' => 'Invoice Progress']],
                'transport' => ['column' => 'transport_name'],
            ],
        ],
        'stock_transactions' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'created_at', 'quantity'],
        ],
        // Not used for list-page pagination (see stock_transactions above for
        // that) -- exists only to feed GroupAggregationService::crossTab() for
        // the stock-valuation pivot report (rows=stocks, joined to products).
        'stocks' => [
            // cost_value/retail_value need `products` joined for cost_price/
            // selling_price even when neither pivot axis is brand/category
            // (e.g. store x store makes no sense, but a future 3rd axis might
            // not touch products) -- so the measure carries its own join too,
            // applied independently of whichever dimensions are chosen.
            'measures' => [
                'qty' => ['column' => 'quantity', 'agg' => 'SUM', 'label' => 'Qty'],
                'cost_value' => [
                    'column' => 'stocks.quantity * products.cost_price', 'agg' => 'SUM', 'raw' => true, 'label' => 'Cost Value',
                    'join' => ['table' => 'products', 'foreign' => 'product_id', 'local' => 'id'],
                ],
                'retail_value' => [
                    'column' => 'stocks.quantity * products.selling_price', 'agg' => 'SUM', 'raw' => true, 'label' => 'Retail Value',
                    'join' => ['table' => 'products', 'foreign' => 'product_id', 'local' => 'id'],
                ],
            ],
            // brand/category are two hops from `stocks` (stocks -> products ->
            // brands/categories), so their `join` is a chain: first reach
            // products via stocks.product_id, then the label table via
            // products.brand_id/category_id.
            'pivotable_columns' => [
                'store' => ['column' => 'store_id', 'join' => ['table' => 'stores', 'foreign' => 'store_id', 'local' => 'id'], 'label_from' => 'stores.name'],
                'brand' => [
                    'column' => 'products.brand_id',
                    'join' => [
                        ['table' => 'products', 'foreign' => 'product_id', 'local' => 'id'],
                        ['table' => 'brands', 'foreign' => 'products.brand_id', 'local' => 'id'],
                    ],
                    'label_from' => 'brands.name',
                ],
                'category' => [
                    'column' => 'products.category_id',
                    'join' => [
                        ['table' => 'products', 'foreign' => 'product_id', 'local' => 'id'],
                        ['table' => 'categories', 'foreign' => 'products.category_id', 'local' => 'id'],
                    ],
                    'label_from' => 'categories.name',
                ],
            ],
        ],
        'customer_orders' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'order_date', 'order_no', 'total_amount', 'created_at'],
            'groupable_columns' => [
                'supplier' => ['column' => 'supplier_id', 'join' => ['table' => 'suppliers', 'foreign' => 'supplier_id', 'local' => 'id'], 'label_from' => 'suppliers.name'],
                'status' => ['column' => 'status'],
                'customerName' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
            ],
        ],
        'supplier_payments' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'payment_date', 'voucher_no', 'amount', 'created_at'],
        ],
        'purchase_invoices' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'invoice_date', 'invoice_no', 'created_at'],
            'groupable_columns' => [
                'supplier' => ['column' => 'supplier_id', 'join' => ['table' => 'suppliers', 'foreign' => 'supplier_id', 'local' => 'id'], 'label_from' => 'suppliers.name'],
            ],
        ],
        'invoices' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'invoice_date', 'invoice_no', 'created_at'],
        ],
        'purchase_returns' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'return_date', 'return_no', 'grand_total', 'created_at'],
            'groupable_columns' => [
                'supplier' => ['column' => 'supplier_id', 'join' => ['table' => 'suppliers', 'foreign' => 'supplier_id', 'local' => 'id'], 'label_from' => 'suppliers.name'],
            ],
        ],
        'inventory_entries' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'entry_date', 'entry_no', 'created_at'],
            'groupable_columns' => [
                'supplier' => ['column' => 'supplier_id', 'join' => ['table' => 'suppliers', 'foreign' => 'supplier_id', 'local' => 'id'], 'label_from' => 'suppliers.name'],
                'product' => ['column' => 'product_id', 'join' => ['table' => 'products', 'foreign' => 'product_id', 'local' => 'id'], 'label_from' => 'products.name'],
                'brand' => ['column' => 'brand_id', 'join' => ['table' => 'brands', 'foreign' => 'brand_id', 'local' => 'id'], 'label_from' => 'brands.name'],
            ],
        ],
        'cash_register_sessions' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'opened_at', 'closed_at', 'status', 'created_at'],
            'groupable_columns' => [
                'counter' => ['column' => 'counter_id', 'join' => ['table' => 'system_configurations', 'foreign' => 'counter_id', 'local' => 'id'], 'label_from' => 'system_configurations.value'],
                'cashier' => ['column' => 'cashier_employee_id', 'join' => ['table' => 'employees', 'foreign' => 'cashier_employee_id', 'local' => 'id'], 'label_from' => 'employees.name'],
                'status' => ['column' => 'status'],
            ],
        ],
        'transport_entries' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'lr_no', 'lr_date', 'created_at'],
            'groupable_columns' => [
                'transport' => ['column' => 'transport_id', 'join' => ['table' => 'transports', 'foreign' => 'transport_id', 'local' => 'id'], 'label_from' => 'transports.name'],
            ],
        ],
        'barcodes' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'barcode', 'batch_no', 'created_at'],
            // Keys cover both Barcode Search and Physical Stock (the same /barcodes list underneath).
            'groupable_columns' => [
                'product' => ['column' => 'product_name'],
                'size' => ['column' => 'size'],
                'design_no' => ['column' => 'design_no'],
                'design' => ['column' => 'design_no'],
                'batch_no' => ['column' => 'batch_no'],
                'batch' => ['column' => 'batch_no'],
                'colour' => ['column' => 'color_name'],
                'mrp' => ['column' => 'mrp'],
                'final_price' => ['column' => 'final_price'],
            ],
        ],
        'sales_approvals' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'approval_date', 'approval_no', 'created_at'],
            'groupable_columns' => [
                'status' => ['column' => 'status'],
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
            ],
        ],
        'dealer_invoices' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'invoice_date', 'invoice_no', 'created_at'],
            'groupable_columns' => [
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
            ],
        ],
        'dealer_invoice_returns' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'return_date', 'return_no', 'created_at'],
            'groupable_columns' => [
                'customer_name' => ['column' => 'customer_id', 'join' => ['table' => 'customers', 'foreign' => 'customer_id', 'local' => 'id'], 'label_from' => 'customers.name'],
            ],
        ],
        'settlements' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'settlement_date', 'batch_no', 'created_at'],
        ],
        'stock_outwards' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'outward_date', 'outward_no', 'created_at'],
        ],
        'attendance' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'date', 'created_at'],
        ],
        'audit_logs' => [
            'mode' => 'cursor',
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'created_at'],
            'groupable_columns' => [
                'user_name' => ['column' => 'user_name'],
                'action' => ['column' => 'action', 'labels' => ChangeLog::ACTIONS],
                'subject' => ['column' => 'subject', 'labels' => ChangeLog::subjects()],
                'label' => ['column' => 'label'],
                'source' => ['column' => 'source', 'labels' => ChangeLog::SOURCES],
                'ip_address' => ['column' => 'ip_address'],
            ],
        ],
    ],
];
