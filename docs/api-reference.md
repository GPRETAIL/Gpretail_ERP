# API reference

Every endpoint under `/api`, grouped by module (808 endpoints). Generated from
`php artisan route:list --sort=definition --json`; regenerate it after changing routes.

- Each signed-in endpoint is also served under `/api/v1/...` with the same behaviour.
- **Auth** means a Sanctum token is required. Signed-in requests also carry the selected store
  (`X-Store-Id`); `ResolveStoreContext` checks it against the user's stores and
  `AuthorizeBusinessAction` checks the user's permission for the controller action.
- Route files: public entry routes in `routes/api.php`, signed-in routes in `routes/api/<module>.php`,
  invoice AI in `routes/invoice_ai.php`.

## Modules

- [Analytical](#analytical) (2)
- [Auth](#auth) (25)
- [Crm](#crm) (47)
- [Dashboards](#dashboards) (26)
- [Finance](#finance) (33)
- [Hr](#hr) (185)
- [Masters](#masters) (124)
- [Notifications](#notifications) (11)
- [Other](#other) (1)
- [Platform](#platform) (29)
- [Sales](#sales) (137)
- [Settings](#settings) (94)
- [Store](#store) (32)
- [Warehouse](#warehouse) (62)

## Analytical

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/supplier-product-analytics` | ProductPurchaseAnalyticsController@supplierProductSummary | yes |
| GET | `/api/supplier-product-analytics/{productId}/history` | ProductPurchaseAnalyticsController@productPurchaseHistory | yes |

## Auth

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/auth/config` | AuthController@config | no |
| POST | `/api/auth/google` | AuthController@google | no |
| POST | `/api/auth/login` | AuthController@login | no |
| POST | `/api/auth/staff-login` | StaffAuthController@login | no |
| POST | `/api/auth/staff-pin` | StaffAuthController@changePin | yes |
| POST | `/api/auth/logout` | AuthController@logout | yes |
| GET | `/api/auth/me` | AuthController@me | yes |
| POST | `/api/auth/counter` | AuthController@counter | yes |
| GET | `/api/auth/counter` | AuthController@counters | yes |
| POST | `/api/auth/change-password` | AuthController@changePassword | yes |
| POST | `/api/admin-auth/login` | AuthController@login | no |
| GET | `/api/local-server-config` | AuthController@localServerConfig | yes |
| PUT | `/api/local-server-config` | AuthController@localServerConfigUpdate | yes |
| GET | `/api/local-server-config/runtime` | AuthController@localServerConfigRuntime | yes |
| POST | `/api/local-server-config/connect` | AuthController@connectToCloud | yes |
| POST | `/api/local-server-config/bootstrap` | AuthController@bootstrapOnPrem | no |
| GET | `/api/local-server-config/counter-installer` | AuthController@localServerCounterInstaller | yes |
| POST | `/api/local-server-config/pause` | AuthController@localServerPause | yes |
| POST | `/api/local-server-config/sync-now` | AuthController@syncNow | yes |
| POST | `/api/local-server-config/recopy` | AuthController@recopyFromCloud | yes |
| GET | `/api/local-server-config/progress` | AuthController@syncProgress | yes |
| POST | `/api/auth/failover-session` | AuthController@failoverSession | yes |
| POST | `/api/auth/failover-session/exchange` | AuthController@exchangeFailoverSession | no |
| GET | `/api/mobile/access` | MobileAccessController@status | yes |
| GET | `/api/me` | AuthController@me | yes |

## Crm

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/customers/dashboard-summary` | CustomerController@dashboardSummary | yes |
| POST | `/api/customers/bulk` | CustomerController@bulk | yes |
| GET | `/api/customers/{id}/profile` | CustomerController@profile | yes |
| GET | `/api/customers/{id}/prices` | CustomerPriceController@index | yes |
| PUT | `/api/customers/{id}/prices` | CustomerPriceController@update | yes |
| GET | `/api/customers/grouped` | CustomerController@groupedSummary | yes |
| GET | `/api/loyalty/balances` | LoyaltyController@balances | yes |
| GET | `/api/loyalty/transactions` | LoyaltyController@transactions | yes |
| GET | `/api/loyalty/settings` | LoyaltyController@settings | yes |
| PUT | `/api/loyalty/settings` | LoyaltyController@saveSettings | yes |
| POST | `/api/loyalty/adjust` | LoyaltyController@adjust | yes |
| POST | `/api/loyalty/expire` | LoyaltyController@expire | yes |
| GET | `/api/loyalty/tiers` | LoyaltyController@tiers | yes |
| PUT | `/api/loyalty/tiers` | LoyaltyController@saveTiers | yes |
| GET | `/api/loyalty/bonus-rules` | LoyaltyController@bonusRules | yes |
| POST | `/api/loyalty/bonus-rules` | LoyaltyController@storeBonusRule | yes |
| PUT | `/api/loyalty/bonus-rules/{id}` | LoyaltyController@updateBonusRule | yes |
| DELETE | `/api/loyalty/bonus-rules/{id}` | LoyaltyController@destroyBonusRule | yes |
| GET | `/api/loyalty/expiring` | LoyaltyController@expiring | yes |
| GET | `/api/crm/analyser` | CustomerAnalyserController@index | yes |
| GET | `/api/crm/analyser/customers` | CustomerAnalyserController@customers | yes |
| GET | `/api/crm/analyser/returning` | CustomerAnalyserController@returning | yes |
| GET | `/api/crm/analyser/celebrations` | CustomerAnalyserController@celebrations | yes |
| GET | `/api/crm/analyser/points` | CustomerAnalyserController@points | yes |
| PUT | `/api/crm/analyser/rules` | CustomerAnalyserController@saveRules | yes |
| POST | `/api/customer-orders/bulk` | CustomerOrderController@bulk | yes |
| GET | `/api/customer-orders/next-order-no` | CustomerOrderController@nextOrderNo | yes |
| POST | `/api/customer-orders/customer-quick-create` | CustomerOrderController@customerQuickCreate | yes |
| GET | `/api/customer-orders/customer-search` | CustomerOrderController@customerSearch | yes |
| GET | `/api/customer-orders/stock-availability` | CustomerOrderController@stockAvailability | yes |
| GET | `/api/customer-orders/stock-products` | CustomerOrderController@stockProducts | yes |
| GET | `/api/customer-orders/grouped` | CustomerOrderController@groupedSummary | yes |
| GET | `/api/customer-orders` | CustomerOrderController@index | yes |
| POST | `/api/customer-orders` | CustomerOrderController@store | yes |
| GET | `/api/customer-orders/{customer_order}` | CustomerOrderController@show | yes |
| PUT|PATCH | `/api/customer-orders/{customer_order}` | CustomerOrderController@update | yes |
| DELETE | `/api/customer-orders/{customer_order}` | CustomerOrderController@destroy | yes |
| GET | `/api/customers` | CustomerController@index | yes |
| POST | `/api/customers` | CustomerController@store | yes |
| GET | `/api/customers/{customer}` | CustomerController@show | yes |
| PUT|PATCH | `/api/customers/{customer}` | CustomerController@update | yes |
| DELETE | `/api/customers/{customer}` | CustomerController@destroy | yes |
| GET | `/api/customer` | CustomerController@index | yes |
| POST | `/api/customer` | CustomerController@store | yes |
| GET | `/api/customer/{customer}` | CustomerController@show | yes |
| PUT|PATCH | `/api/customer/{customer}` | CustomerController@update | yes |
| DELETE | `/api/customer/{customer}` | CustomerController@destroy | yes |

## Dashboards

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/dashboard/overview` | DashboardController@overview | yes |
| GET | `/api/dashboard/fast-moving` | DashboardController@fastMoving | yes |
| GET | `/api/dashboard/warehouse` | DashboardController@warehouse | yes |
| GET | `/api/dashboard/summary` | DashboardController@summary | yes |
| GET | `/api/dashboard/attention-summary` | DashboardController@attentionSummary | yes |
| GET | `/api/dashboard/layout` | DashboardLayoutController@index | yes |
| PUT | `/api/dashboard/layout/{tabKey}` | DashboardLayoutController@update | yes |
| DELETE | `/api/dashboard/layout/{tabKey}` | DashboardLayoutController@reset | yes |
| GET | `/api/dashboard` | DashboardController@index | yes |
| GET | `/api/warehouse/dashboard/export` | WarehouseDashboardController@export | yes |
| GET | `/api/warehouse/dashboard/inventory` | WarehouseDashboardController@inventory | yes |
| GET | `/api/warehouse/dashboard/incoming` | WarehouseDashboardController@incoming | yes |
| GET | `/api/warehouse/dashboard/outgoing` | WarehouseDashboardController@outgoing | yes |
| GET | `/api/warehouse/dashboard/alerts` | WarehouseDashboardController@alerts | yes |
| GET | `/api/warehouse/dashboard/activity` | WarehouseDashboardController@activity | yes |
| GET | `/api/warehouse/dashboard` | WarehouseDashboardController@index | yes |
| GET | `/api/sales/dashboard/export` | SalesDashboardController@export | yes |
| GET | `/api/sales/dashboard` | SalesDashboardController@index | yes |
| GET | `/api/finance/dashboard` | FinanceDashboardController@index | yes |
| GET | `/api/hrms/dashboard` | HrDashboardController@index | yes |
| GET | `/api/store/dashboard` | StoreDashboardController@index | yes |
| GET | `/api/masters/dashboard` | MastersDashboardController@index | yes |
| GET | `/api/settings/dashboard` | SettingsDashboardController@index | yes |
| GET | `/api/analytical/dashboard` | AnalyticalDashboardController@index | yes |
| GET | `/api/crm/dashboard/export` | CrmDashboardController@export | yes |
| GET | `/api/crm/dashboard` | CrmDashboardController@index | yes |

## Finance

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/accounting/home` | AccountingController@home | yes |
| GET | `/api/accounting/accounts` | AccountingController@accounts | yes |
| POST | `/api/accounting/accounts` | AccountingController@storeAccount | yes |
| PUT | `/api/accounting/accounts/{id}` | AccountingController@updateAccount | yes |
| DELETE | `/api/accounting/accounts/{id}` | AccountingController@destroyAccount | yes |
| GET | `/api/accounting/accounts/{id}/ledger` | AccountingController@ledger | yes |
| GET | `/api/accounting/daybook` | AccountingController@daybook | yes |
| GET | `/api/accounting/vouchers/{id}` | AccountingController@voucher | yes |
| POST | `/api/accounting/vouchers` | AccountingController@storeVoucher | yes |
| PUT | `/api/accounting/vouchers/{id}` | AccountingController@updateVoucher | yes |
| DELETE | `/api/accounting/vouchers/{id}` | AccountingController@destroyVoucher | yes |
| GET | `/api/accounting/trial-balance` | AccountingController@trialBalance | yes |
| GET | `/api/accounting/profit-loss` | AccountingController@profitAndLoss | yes |
| GET | `/api/accounting/balance-sheet` | AccountingController@balanceSheet | yes |
| GET | `/api/accounting/outstanding` | AccountingController@outstanding | yes |
| GET | `/api/accounting/summary-layouts` | AccountingController@summaryLayouts | yes |
| GET | `/api/accounting/summary/{dataset}` | AccountingController@summary | yes |
| POST | `/api/accounting/repost` | AccountingController@repost | yes |
| GET | `/api/opening-balances/ledgers` | OpeningBalanceController@ledgers | yes |
| PUT | `/api/opening-balances/ledgers` | OpeningBalanceController@saveLedgers | yes |
| GET | `/api/opening-balances/bills` | OpeningBalanceController@bills | yes |
| POST | `/api/opening-balances/bills` | OpeningBalanceController@storeBill | yes |
| POST | `/api/opening-balances/bills/import` | OpeningBalanceController@importBills | yes |
| PUT | `/api/opening-balances/bills/{id}` | OpeningBalanceController@updateBill | yes |
| DELETE | `/api/opening-balances/bills/{id}` | OpeningBalanceController@destroyBill | yes |
| GET | `/api/supplier-payments/dashboard-summary` | SupplierPaymentController@dashboardSummary | yes |
| GET | `/api/supplier-payments/pending` | SupplierPaymentController@pending | yes |
| GET | `/api/supplier-payments/pending/{type}/{id}/details` | SupplierPaymentController@pendingDetails | yes |
| GET | `/api/supplier-payments/history` | SupplierPaymentController@history | yes |
| GET | `/api/supplier-payments` | SupplierPaymentController@index | yes |
| POST | `/api/supplier-payments` | SupplierPaymentController@store | yes |
| GET | `/api/gst/gstr1` | GstReturnController@gstr1 | yes |
| GET | `/api/gst/gstr3b` | GstReturnController@gstr3b | yes |

## Hr

| Method | Path | Controller action | Auth |
|---|---|---|---|
| POST | `/api/employees/bulk` | EmployeeController@bulkImport | yes |
| GET | `/api/hr-designations/{id}` | HrConfigurationController@designationsShow | yes |
| PUT | `/api/hr-designations/{id}` | HrConfigurationController@designationsUpdate | yes |
| DELETE | `/api/hr-designations/{id}` | HrConfigurationController@designationsDestroy | yes |
| GET | `/api/hr-designations` | HrConfigurationController@designationsIndex | yes |
| POST | `/api/hr-designations` | HrConfigurationController@designationsStore | yes |
| GET | `/api/hr-departments/{id}` | HrConfigurationController@departmentsShow | yes |
| PUT | `/api/hr-departments/{id}` | HrConfigurationController@departmentsUpdate | yes |
| DELETE | `/api/hr-departments/{id}` | HrConfigurationController@departmentsDestroy | yes |
| GET | `/api/hr-departments` | HrConfigurationController@departmentsIndex | yes |
| POST | `/api/hr-departments` | HrConfigurationController@departmentsStore | yes |
| GET | `/api/hr-sections/{id}` | HrConfigurationController@departmentsShow | yes |
| PUT | `/api/hr-sections/{id}` | HrConfigurationController@departmentsUpdate | yes |
| DELETE | `/api/hr-sections/{id}` | HrConfigurationController@departmentsDestroy | yes |
| GET | `/api/hr-sections` | HrConfigurationController@departmentsIndex | yes |
| POST | `/api/hr-sections` | HrConfigurationController@departmentsStore | yes |
| GET|POST|PUT|DELETE | `/api/hr-{type}/{id?}` | HrConfigurationController@handleType | yes |
| GET | `/api/employees/dashboard-summary` | EmployeeController@dashboardSummary | yes |
| POST | `/api/employees/{id}/upload` | EmployeeController@uploadDocument | yes |
| POST | `/api/employees/{id}/education-certificate` | EmployeeController@educationCertificate | yes |
| GET | `/api/employees/{id}/document-url` | EmployeeController@documentUrl | yes |
| GET | `/api/employees/grouped` | EmployeeController@groupedSummary | yes |
| GET | `/api/employees` | EmployeeController@index | yes |
| POST | `/api/employees` | EmployeeController@store | yes |
| GET | `/api/employees/{employee}` | EmployeeController@show | yes |
| PUT|PATCH | `/api/employees/{employee}` | EmployeeController@update | yes |
| DELETE | `/api/employees/{employee}` | EmployeeController@destroy | yes |
| GET | `/api/attendance/today` | AttendanceController@today | yes |
| POST | `/api/attendance/check-in` | AttendanceController@checkIn | yes |
| POST | `/api/attendance/check-out` | AttendanceController@checkOut | yes |
| POST | `/api/attendance/mark-leave` | AttendanceController@markLeave | yes |
| GET|POST|PUT | `/api/attendance/settings` | AttendanceController@settings | yes |
| GET | `/api/attendance/me` | AttendanceController@me | yes |
| POST | `/api/attendance/self-punch` | AttendanceController@selfPunch | yes |
| POST | `/api/attendance/punch` | AttendanceController@punch | yes |
| POST | `/api/attendance/mark` | AttendanceController@mark | yes |
| POST | `/api/attendance/import` | AttendanceController@import | yes |
| GET | `/api/attendance/punches` | AttendanceController@punches | yes |
| GET | `/api/attendance/punches/{id}/photo` | AttendanceController@punchPhoto | yes |
| GET | `/api/attendance/monthly` | AttendanceController@monthly | yes |
| POST | `/api/holidays/copy-year` | HolidayController@copyYear | yes |
| GET | `/api/holidays` | HolidayController@index | yes |
| POST | `/api/holidays` | HolidayController@store | yes |
| PUT|PATCH | `/api/holidays/{holiday}` | HolidayController@update | yes |
| DELETE | `/api/holidays/{holiday}` | HolidayController@destroy | yes |
| GET | `/api/leave-types` | LeaveTypeController@index | yes |
| POST | `/api/leave-types` | LeaveTypeController@store | yes |
| PUT|PATCH | `/api/leave-types/{leave_type}` | LeaveTypeController@update | yes |
| DELETE | `/api/leave-types/{leave_type}` | LeaveTypeController@destroy | yes |
| POST | `/api/leave-policies/allocate` | LeavePolicyController@allocate | yes |
| GET | `/api/leave-policies` | LeavePolicyController@index | yes |
| POST | `/api/leave-policies` | LeavePolicyController@store | yes |
| PUT|PATCH | `/api/leave-policies/{leave_policy}` | LeavePolicyController@update | yes |
| DELETE | `/api/leave-policies/{leave_policy}` | LeavePolicyController@destroy | yes |
| GET | `/api/leave/mine` | LeaveApplicationController@mine | yes |
| GET | `/api/leave/balances` | LeaveApplicationController@balances | yes |
| GET | `/api/leave/ledger` | LeaveApplicationController@ledger | yes |
| POST | `/api/leave-applications/{id}/approve` | LeaveApplicationController@approve | yes |
| POST | `/api/leave-applications/{id}/reject` | LeaveApplicationController@reject | yes |
| POST | `/api/leave-applications/{id}/cancel` | LeaveApplicationController@cancel | yes |
| GET | `/api/leave-applications` | LeaveApplicationController@index | yes |
| POST | `/api/leave-applications` | LeaveApplicationController@store | yes |
| GET | `/api/payroll-runs` | PayrollController@index | yes |
| POST | `/api/payroll-runs/prepare` | PayrollController@prepare | yes |
| GET | `/api/payroll-runs/{id}` | PayrollController@show | yes |
| POST | `/api/payroll-runs/{id}/submit` | PayrollController@submit | yes |
| POST | `/api/payroll-runs/{id}/mark-paid` | PayrollController@markPaid | yes |
| POST | `/api/payroll-runs/{id}/reopen` | PayrollController@reopen | yes |
| GET | `/api/payroll-runs/{id}/report/{report}` | PayrollReportController@show | yes |
| GET | `/api/payslips/{id}` | PayrollController@slip | yes |
| GET | `/api/my-payslips` | PayrollController@mine | yes |
| GET | `/api/my-payslips/{id}` | PayrollController@mySlip | yes |
| GET | `/api/payroll/structures` | SalaryStructureController@index | yes |
| POST | `/api/payroll/structures` | SalaryStructureController@store | yes |
| PUT | `/api/payroll/structures/{id}` | SalaryStructureController@update | yes |
| POST | `/api/payroll/components` | SalaryStructureController@saveComponent | yes |
| PUT | `/api/payroll/components/{id}` | SalaryStructureController@saveComponent | yes |
| GET | `/api/payroll/settings` | PayrollSettingsController@show | yes |
| PUT | `/api/payroll/settings` | PayrollSettingsController@update | yes |
| GET | `/api/payroll/additional` | AdditionalPayController@index | yes |
| POST | `/api/payroll/additional` | AdditionalPayController@store | yes |
| DELETE | `/api/payroll/additional/{id}` | AdditionalPayController@destroy | yes |
| GET | `/api/shift-roster` | RosterController@week | yes |
| PUT | `/api/shift-roster/cell` | RosterController@set | yes |
| POST | `/api/shift-roster/bulk` | RosterController@bulk | yes |
| POST | `/api/shift-roster/copy-week` | RosterController@copyWeek | yes |
| GET | `/api/overtime` | OvertimeController@index | yes |
| POST | `/api/overtime/decide` | OvertimeController@decide | yes |
| GET | `/api/staff-requests/mine` | HrRequestController@mine | yes |
| GET | `/api/staff-requests` | HrRequestController@index | yes |
| POST | `/api/staff-requests` | HrRequestController@store | yes |
| POST | `/api/staff-requests/{id}/approve` | HrRequestController@approve | yes |
| POST | `/api/staff-requests/{id}/reject` | HrRequestController@reject | yes |
| POST | `/api/staff-requests/{id}/cancel` | HrRequestController@cancel | yes |
| GET | `/api/employee-movements` | MovementController@index | yes |
| POST | `/api/employee-movements` | MovementController@store | yes |
| POST | `/api/employee-movements/{id}/cancel` | MovementController@cancel | yes |
| GET | `/api/staff-money/mine` | StaffMoneyController@mine | yes |
| GET | `/api/staff-loans` | StaffMoneyController@loans | yes |
| POST | `/api/staff-loans` | StaffMoneyController@requestLoan | yes |
| POST | `/api/staff-loans/{id}/decide` | StaffMoneyController@decideLoan | yes |
| POST | `/api/staff-loans/{id}/disburse` | StaffMoneyController@disburse | yes |
| POST | `/api/staff-loans/{id}/skip-month` | StaffMoneyController@skipMonth | yes |
| POST | `/api/staff-loans/{id}/repay` | StaffMoneyController@repay | yes |
| POST | `/api/staff-loans/{id}/cancel` | StaffMoneyController@cancelLoan | yes |
| GET | `/api/staff-loans/{id}/recoveries` | StaffMoneyController@recoveries | yes |
| GET | `/api/expense-claims` | StaffMoneyController@claims | yes |
| POST | `/api/expense-claims` | StaffMoneyController@submitClaim | yes |
| POST | `/api/expense-claims/{id}/decide` | StaffMoneyController@decideClaim | yes |
| POST | `/api/expense-claims/{id}/pay` | StaffMoneyController@payClaim | yes |
| POST | `/api/expense-claims/{id}/cancel` | StaffMoneyController@cancelClaim | yes |
| GET | `/api/expense-claims/{id}/bill` | StaffMoneyController@bill | yes |
| GET | `/api/leave-encashments` | StaffMoneyController@encashments | yes |
| POST | `/api/leave-encashments` | StaffMoneyController@encash | yes |
| POST | `/api/leave-encashments/{id}/cancel` | StaffMoneyController@cancelEncashment | yes |
| GET | `/api/separations/mine` | SeparationController@mine | yes |
| POST | `/api/separations/resign` | SeparationController@resign | yes |
| GET | `/api/separations/report` | SeparationController@report | yes |
| GET | `/api/separations` | SeparationController@index | yes |
| POST | `/api/separations` | SeparationController@record | yes |
| POST | `/api/separations/{id}/withdraw` | SeparationController@withdraw | yes |
| POST | `/api/separations/{id}/accept` | SeparationController@accept | yes |
| POST | `/api/separations/{id}/reject` | SeparationController@reject | yes |
| POST | `/api/separations/{id}/amend` | SeparationController@amend | yes |
| POST | `/api/separations/{id}/interview` | SeparationController@interview | yes |
| POST | `/api/separations/{id}/relieve` | SeparationController@relieve | yes |
| GET | `/api/final-settlements` | FinalSettlementController@index | yes |
| POST | `/api/final-settlements/prepare` | FinalSettlementController@prepare | yes |
| GET | `/api/final-settlements/{id}` | FinalSettlementController@show | yes |
| POST | `/api/final-settlements/{id}/submit` | FinalSettlementController@submit | yes |
| POST | `/api/final-settlements/{id}/mark-paid` | FinalSettlementController@markPaid | yes |
| POST | `/api/final-settlements/{id}/reopen` | FinalSettlementController@reopen | yes |
| GET | `/api/tax-declarations/mine` | TaxDeclarationController@mine | yes |
| PUT | `/api/tax-declarations/mine` | TaxDeclarationController@save | yes |
| POST | `/api/tax-declarations/mine/submit` | TaxDeclarationController@submit | yes |
| POST | `/api/tax-declaration-items/{id}/proof` | TaxDeclarationController@uploadProof | yes |
| GET | `/api/tax-declaration-items/{id}/proof` | TaxDeclarationController@proof | yes |
| POST | `/api/tax-declaration-items/{id}/verify` | TaxDeclarationController@verify | yes |
| GET | `/api/tax-declarations` | TaxDeclarationController@index | yes |
| GET | `/api/tax-declarations/employee/{employeeId}` | TaxDeclarationController@show | yes |
| PUT | `/api/tax-declarations/employee/{employeeId}` | TaxDeclarationController@saveFor | yes |
| POST | `/api/tax-declarations/{id}/lock` | TaxDeclarationController@lock | yes |
| GET | `/api/tds/rules` | IncomeTaxController@rules | yes |
| PUT | `/api/tds/rules` | IncomeTaxController@saveRules | yes |
| GET | `/api/tds/challans` | IncomeTaxController@challans | yes |
| POST | `/api/tds/challans` | IncomeTaxController@storeChallan | yes |
| PUT | `/api/tds/challans/{id}` | IncomeTaxController@updateChallan | yes |
| DELETE | `/api/tds/challans/{id}` | IncomeTaxController@destroyChallan | yes |
| GET | `/api/tds/register` | IncomeTaxController@register | yes |
| GET | `/api/tds/form16` | IncomeTaxController@form16 | yes |
| GET | `/api/tds/form24q` | IncomeTaxController@form24q | yes |
| GET | `/api/staff-app/home` | StaffAppController@home | yes |
| GET | `/api/staff-app/inbox` | StaffAppController@inbox | yes |
| GET | `/api/staff-app/profile` | StaffAppController@profile | yes |
| GET | `/api/staff-app/team` | StaffAppController@team | yes |
| GET | `/api/staff-app/attendance-month` | StaffAppController@attendanceMonth | yes |
| GET | `/api/staff-app/attendance-day` | StaffAppController@attendanceDay | yes |
| GET | `/api/staff-app/team-on-leave` | StaffAppController@teamOnLeave | yes |
| GET | `/api/staff-company/announcements` | StaffCompanyController@announcements | yes |
| POST | `/api/staff-company/announcements/{id}/read` | StaffCompanyController@readAnnouncement | yes |
| POST | `/api/staff-company/announcements/{id}/acknowledge` | StaffCompanyController@acknowledgeAnnouncement | yes |
| GET | `/api/staff-company/tickets` | StaffCompanyController@tickets | yes |
| POST | `/api/staff-company/tickets` | StaffCompanyController@createTicket | yes |
| GET | `/api/staff-company/tickets/{id}` | StaffCompanyController@ticket | yes |
| POST | `/api/staff-company/tickets/{id}/reply` | StaffCompanyController@replyTicket | yes |
| GET | `/api/staff-company/directory` | StaffCompanyController@directory | yes |
| GET | `/api/staff-company/celebrations` | StaffCompanyController@celebrations | yes |
| GET | `/api/staff-company/documents` | StaffCompanyController@documents | yes |
| GET | `/api/staff-company/documents/{id}/download` | StaffCompanyController@downloadDocument | yes |
| GET | `/api/company-announcements` | HrAnnouncementController@index | yes |
| POST | `/api/company-announcements` | HrAnnouncementController@store | yes |
| PUT | `/api/company-announcements/{id}` | HrAnnouncementController@update | yes |
| DELETE | `/api/company-announcements/{id}` | HrAnnouncementController@destroy | yes |
| GET | `/api/helpdesk-tickets` | HrTicketController@index | yes |
| GET | `/api/helpdesk-tickets/{id}` | HrTicketController@show | yes |
| POST | `/api/helpdesk-tickets/{id}/reply` | HrTicketController@reply | yes |
| PUT | `/api/helpdesk-tickets/{id}/status` | HrTicketController@setStatus | yes |
| GET | `/api/employee-documents` | HrDocumentController@index | yes |
| POST | `/api/employee-documents` | HrDocumentController@store | yes |
| GET | `/api/employee-documents/{id}/download` | HrDocumentController@download | yes |
| DELETE | `/api/employee-documents/{id}` | HrDocumentController@destroy | yes |
| GET | `/api/staff-app-setup` | StaffAppSetupController@index | yes |
| POST | `/api/staff-app-setup/{id}/pin` | StaffAppSetupController@setPin | yes |
| POST | `/api/staff-app-setup/{id}/disable` | StaffAppSetupController@disable | yes |
| POST | `/api/staff-app-setup/{id}/sign-out` | StaffAppSetupController@signOut | yes |

## Masters

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/lookups` | LookupController@index | yes |
| POST | `/api/brands/bulk` | BrandController@bulkImport | yes |
| POST | `/api/items/bulk` | ItemController@bulkImport | yes |
| POST | `/api/products/bulk` | ProductController@bulkImport | yes |
| POST | `/api/suppliers/bulk` | SupplierController@bulkImport | yes |
| POST | `/api/transports/bulk` | TransportController@bulkImport | yes |
| POST | `/api/agents/bulk` | AgentController@bulkImport | yes |
| POST | `/api/taxes/bulk` | TaxController@bulkImport | yes |
| POST | `/api/sizes/bulk` | SizeController@bulkImport | yes |
| POST | `/api/size-groups/bulk` | SizeController@bulkImport | yes |
| POST | `/api/attributes/{type}/bulk` | ProductAttributeController@bulkImport | yes |
| POST | `/api/configurations/{type}/bulk` | ConfigurationController@bulkImport | yes |
| GET | `/api/configurations/counter` | ConfigurationController@getCounters | yes |
| GET | `/api/configurations/{key}` | ConfigurationController@show | yes |
| POST | `/api/configurations/{type}` | ConfigurationController@storeType | yes |
| GET | `/api/configurations/{type}/{id}` | ConfigurationController@showType | yes |
| PUT | `/api/configurations/{type}/{id}` | ConfigurationController@updateType | yes |
| DELETE | `/api/configurations/{type}/{id}` | ConfigurationController@destroyType | yes |
| GET | `/api/configurations` | ConfigurationController@index | yes |
| POST | `/api/configurations` | ConfigurationController@store | yes |
| GET | `/api/attributes/{type}/{id}` | ProductAttributeController@showByType | yes |
| GET | `/api/attributes/{type}` | ProductAttributeController@indexByType | yes |
| POST | `/api/attributes/{type}` | ProductAttributeController@storeByType | yes |
| PUT | `/api/attributes/{type}/{id}` | ProductAttributeController@updateByType | yes |
| DELETE | `/api/attributes/{type}/{id}` | ProductAttributeController@destroyByType | yes |
| GET | `/api/size-groups/{id}` | SizeController@groupsShow | yes |
| GET | `/api/size-groups` | SizeController@groupsIndex | yes |
| POST | `/api/size-groups` | SizeController@groupsStore | yes |
| PUT | `/api/size-groups/{id}` | SizeController@groupsUpdate | yes |
| DELETE | `/api/size-groups/{id}` | SizeController@groupsDestroy | yes |
| GET | `/api/sizes` | SizeController@index | yes |
| POST | `/api/sizes` | SizeController@store | yes |
| GET | `/api/sizes/{size}` | SizeController@show | yes |
| PUT|PATCH | `/api/sizes/{size}` | SizeController@update | yes |
| DELETE | `/api/sizes/{size}` | SizeController@destroy | yes |
| GET | `/api/items/dashboard-summary` | ItemController@dashboardSummary | yes |
| GET | `/api/items/grouped` | ItemController@groupedSummary | yes |
| GET | `/api/items` | ItemController@index | yes |
| POST | `/api/items` | ItemController@store | yes |
| GET | `/api/items/{item}` | ItemController@show | yes |
| PUT|PATCH | `/api/items/{item}` | ItemController@update | yes |
| DELETE | `/api/items/{item}` | ItemController@destroy | yes |
| GET | `/api/services` | ServiceController@index | yes |
| POST | `/api/services` | ServiceController@store | yes |
| PUT|PATCH | `/api/services/{service}` | ServiceController@update | yes |
| DELETE | `/api/services/{service}` | ServiceController@destroy | yes |
| GET | `/api/products/dashboard-summary` | ProductController@dashboardSummary | yes |
| GET | `/api/products/barcode/{barcode}` | ProductController@findByBarcode | yes |
| GET | `/api/products/grouped` | ProductController@groupedSummary | yes |
| GET | `/api/products` | ProductController@index | yes |
| POST | `/api/products` | ProductController@store | yes |
| GET | `/api/products/{product}` | ProductController@show | yes |
| PUT|PATCH | `/api/products/{product}` | ProductController@update | yes |
| DELETE | `/api/products/{product}` | ProductController@destroy | yes |
| GET | `/api/product` | ProductController@index | yes |
| POST | `/api/product` | ProductController@store | yes |
| GET | `/api/product/{product}` | ProductController@show | yes |
| PUT|PATCH | `/api/product/{product}` | ProductController@update | yes |
| DELETE | `/api/product/{product}` | ProductController@destroy | yes |
| GET | `/api/brands/grouped` | BrandController@groupedSummary | yes |
| GET | `/api/brand` | BrandController@index | yes |
| POST | `/api/brand` | BrandController@store | yes |
| GET | `/api/brand/{brand}` | BrandController@show | yes |
| PUT|PATCH | `/api/brand/{brand}` | BrandController@update | yes |
| DELETE | `/api/brand/{brand}` | BrandController@destroy | yes |
| GET | `/api/brands` | BrandController@index | yes |
| POST | `/api/brands` | BrandController@store | yes |
| GET | `/api/brands/{brand}` | BrandController@show | yes |
| PUT|PATCH | `/api/brands/{brand}` | BrandController@update | yes |
| DELETE | `/api/brands/{brand}` | BrandController@destroy | yes |
| GET | `/api/categories` | CategoryController@index | yes |
| POST | `/api/categories` | CategoryController@store | yes |
| GET | `/api/categories/{category}` | CategoryController@show | yes |
| PUT|PATCH | `/api/categories/{category}` | CategoryController@update | yes |
| DELETE | `/api/categories/{category}` | CategoryController@destroy | yes |
| GET | `/api/category` | CategoryController@index | yes |
| POST | `/api/category` | CategoryController@store | yes |
| GET | `/api/category/{category}` | CategoryController@show | yes |
| PUT|PATCH | `/api/category/{category}` | CategoryController@update | yes |
| DELETE | `/api/category/{category}` | CategoryController@destroy | yes |
| GET | `/api/taxes/grouped` | TaxController@groupedSummary | yes |
| GET | `/api/tax` | TaxController@index | yes |
| POST | `/api/tax` | TaxController@store | yes |
| GET | `/api/tax/{tax}` | TaxController@show | yes |
| PUT|PATCH | `/api/tax/{tax}` | TaxController@update | yes |
| DELETE | `/api/tax/{tax}` | TaxController@destroy | yes |
| GET | `/api/taxes` | TaxController@index | yes |
| POST | `/api/taxes` | TaxController@store | yes |
| GET | `/api/taxes/{tax}` | TaxController@show | yes |
| PUT|PATCH | `/api/taxes/{tax}` | TaxController@update | yes |
| DELETE | `/api/taxes/{tax}` | TaxController@destroy | yes |
| GET | `/api/suppliers/grouped` | SupplierController@groupedSummary | yes |
| GET | `/api/suppliers` | SupplierController@index | yes |
| POST | `/api/suppliers` | SupplierController@store | yes |
| GET | `/api/suppliers/{supplier}` | SupplierController@show | yes |
| PUT|PATCH | `/api/suppliers/{supplier}` | SupplierController@update | yes |
| DELETE | `/api/suppliers/{supplier}` | SupplierController@destroy | yes |
| GET | `/api/supplier` | SupplierController@index | yes |
| POST | `/api/supplier` | SupplierController@store | yes |
| GET | `/api/supplier/{supplier}` | SupplierController@show | yes |
| PUT|PATCH | `/api/supplier/{supplier}` | SupplierController@update | yes |
| DELETE | `/api/supplier/{supplier}` | SupplierController@destroy | yes |
| GET | `/api/agents/grouped` | AgentController@groupedSummary | yes |
| GET | `/api/agents` | AgentController@index | yes |
| POST | `/api/agents` | AgentController@store | yes |
| GET | `/api/agents/{agent}` | AgentController@show | yes |
| PUT|PATCH | `/api/agents/{agent}` | AgentController@update | yes |
| DELETE | `/api/agents/{agent}` | AgentController@destroy | yes |
| GET | `/api/agent` | AgentController@index | yes |
| POST | `/api/agent` | AgentController@store | yes |
| GET | `/api/agent/{agent}` | AgentController@show | yes |
| PUT|PATCH | `/api/agent/{agent}` | AgentController@update | yes |
| DELETE | `/api/agent/{agent}` | AgentController@destroy | yes |
| GET | `/api/transports/grouped` | TransportController@groupedSummary | yes |
| GET | `/api/transports` | TransportController@index | yes |
| POST | `/api/transports` | TransportController@store | yes |
| GET | `/api/transports/{transport}` | TransportController@show | yes |
| PUT|PATCH | `/api/transports/{transport}` | TransportController@update | yes |
| DELETE | `/api/transports/{transport}` | TransportController@destroy | yes |
| GET | `/api/transport` | TransportController@index | yes |
| POST | `/api/transport` | TransportController@store | yes |
| GET | `/api/transport/{transport}` | TransportController@show | yes |
| PUT|PATCH | `/api/transport/{transport}` | TransportController@update | yes |
| DELETE | `/api/transport/{transport}` | TransportController@destroy | yes |

## Notifications

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/notifications/push/config` | PushSubscriptionController@config | yes |
| POST | `/api/notifications/push/subscription` | PushSubscriptionController@store | yes |
| DELETE | `/api/notifications/push/subscription` | PushSubscriptionController@destroy | yes |
| GET | `/api/notification-preferences` | NotificationPreferenceController@show | yes |
| PUT | `/api/notification-preferences` | NotificationPreferenceController@update | yes |
| POST | `/api/realtime/auth` | RealtimeController@auth | yes |
| GET | `/api/notifications` | NotificationController@index | yes |
| GET | `/api/notifications/banners` | NotificationController@banners | yes |
| GET | `/api/notifications/unread-count` | NotificationController@unreadCount | yes |
| POST | `/api/notifications/{id}/read` | NotificationController@markRead | yes |
| POST | `/api/notifications/read-all` | NotificationController@markAllRead | yes |

## Other

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/health` | Closure | no |

## Platform

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/activation/status` | ActivationController@status | no |
| POST | `/api/activation/register` | ActivationController@register | no |
| POST | `/api/activation/bootstrap-register` | ActivationController@bootstrapRegister | no |
| POST | `/api/activation/set-password` | ActivationController@setPassword | no |
| GET | `/api/activation/password-setup-check` | ActivationController@passwordSetupCheck | no |
| GET | `/api/connector/web-config` | SyncController@webConfig | no |
| GET | `/api/connector/app-version` | SyncController@counterAppVersion | no |
| GET | `/api/connector/app-bundle` | SyncController@counterAppBundle | no |
| POST | `/api/sync/heartbeat` | SyncController@heartbeat | no |
| GET | `/api/sync/outbound/next` | SyncController@outboundNext | no |
| POST | `/api/sync/outbound/ack` | SyncController@outboundAck | no |
| GET|POST | `/api/sync/run-cycle` | SyncController@runCycle | no |
| GET | `/api/sync/catch-up-export` | SyncController@catchUpExport | no |
| POST | `/api/sync/register-node` | SyncController@registerNode | no |
| GET | `/api/sync/users` | SyncController@users | no |
| POST | `/api/sync/failover-session` | SyncController@failoverSession | no |
| POST | `/api/sync/remote-support/{operation}` | SyncController@remoteSupport | no |
| POST | `/api/sync/session-user` | SyncController@sessionUser | no |
| GET | `/api/sync/outbound/count` | SyncController@outboundCount | no |
| GET | `/api/sync/nodes` | SyncController@nodes | yes |
| GET | `/api/sync/outbox` | SyncController@outboxEvents | yes |
| POST | `/api/sync/outbox/{id}/retry` | SyncController@retryOutboxEvent | yes |
| POST | `/api/sync/outbox/retry-all` | SyncController@retryAllFailed | yes |
| GET | `/api/company-stores` | StoreActivationController@index | yes |
| POST | `/api/company-stores/sync` | StoreActivationController@sync | yes |
| POST | `/api/company-stores/activate` | StoreActivationController@activate | yes |
| POST | `/api/client-errors` | ClientErrorController@store | yes |
| GET | `/api/companies/tenant-sync/overview` | StoreActivationController@overview | yes |
| POST | `/api/companies/tenant-sync/pull` | StoreActivationController@sync | yes |

## Sales

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/incentives/rules` | IncentiveController@rules | yes |
| POST | `/api/incentives/rules` | IncentiveController@storeRule | yes |
| PUT | `/api/incentives/rules/{id}` | IncentiveController@updateRule | yes |
| DELETE | `/api/incentives/rules/{id}` | IncentiveController@destroyRule | yes |
| GET | `/api/incentives/targets` | IncentiveController@targets | yes |
| PUT | `/api/incentives/targets` | IncentiveController@saveTargets | yes |
| GET | `/api/incentives/options` | IncentiveController@options | yes |
| GET | `/api/incentives/explain` | IncentiveController@explain | yes |
| GET | `/api/incentives/report` | IncentiveController@report | yes |
| POST | `/api/incentives/approve` | IncentiveController@approve | yes |
| GET | `/api/loyalty-redeem/quote` | LoyaltyRedeemController@quote | yes |
| POST | `/api/loyalty-redeem/otp` | LoyaltyRedeemController@sendOtp | yes |
| POST | `/api/loyalty-redeem/otp/{id}/verify` | LoyaltyRedeemController@verifyOtp | yes |
| GET | `/api/gift-credits/lookup` | GiftCreditController@lookup | yes |
| GET | `/api/gift-vouchers` | GiftVoucherController@index | yes |
| POST | `/api/gift-vouchers` | GiftVoucherController@store | yes |
| GET | `/api/gift-vouchers/{id}` | GiftVoucherController@show | yes |
| POST | `/api/gift-vouchers/{id}/cancel` | GiftVoucherController@cancel | yes |
| GET | `/api/gift-coupons` | GiftCouponController@index | yes |
| POST | `/api/gift-coupons` | GiftCouponController@store | yes |
| GET | `/api/gift-coupons/{id}` | GiftCouponController@show | yes |
| POST | `/api/gift-coupons/{id}/cancel` | GiftCouponController@cancel | yes |
| GET | `/api/bill-reprints` | BillReprintController@index | yes |
| GET | `/api/bill-reprints/{type}/{id}` | BillReprintController@show | yes |
| GET | `/api/bill-reprints/{type}/{id}/history` | BillReprintController@history | yes |
| POST | `/api/bill-reprints/{type}/{id}/log` | BillReprintController@log | yes |
| GET | `/api/dealer-receipts/dealers` | DealerReceiptController@dealers | yes |
| GET | `/api/dealer-receipts/open-invoices` | DealerReceiptController@openInvoices | yes |
| GET | `/api/dealer-receipts` | DealerReceiptController@index | yes |
| POST | `/api/dealer-receipts` | DealerReceiptController@store | yes |
| GET | `/api/dealer-receipts/{id}` | DealerReceiptController@show | yes |
| DELETE | `/api/dealer-receipts/{id}` | DealerReceiptController@destroy | yes |
| GET | `/api/deliveries/bill` | DeliveryController@bill | yes |
| GET | `/api/deliveries/pending` | DeliveryController@pending | yes |
| GET | `/api/deliveries/scan` | DeliveryController@scan | yes |
| GET | `/api/deliveries` | DeliveryController@index | yes |
| POST | `/api/deliveries` | DeliveryController@store | yes |
| GET | `/api/pos-sales/next-bill-no` | PosSaleController@nextBillNo | yes |
| GET | `/api/pos-sales/offline/series` | PosOfflineController@series | yes |
| GET | `/api/pos-sales/offline/catalog` | PosOfflineController@catalog | yes |
| GET | `/api/pos-sales/offline/review` | PosOfflineController@review | yes |
| POST | `/api/pos-sales/offline/review/{id}` | PosOfflineController@markReviewed | yes |
| GET | `/api/pos-sales/latest-document` | PosSaleController@latestDocument | yes |
| GET | `/api/pos-sale/next-bill-no` | PosSaleController@nextBillNo | yes |
| GET | `/api/pos-sales/salesman-lookup` | PosSaleController@salesmanLookup | yes |
| GET | `/api/pos-sales/salespeople` | PosSaleController@salespeople | yes |
| GET | `/api/pos-sales/billing-date` | PosSaleController@billingDate | yes |
| POST | `/api/pos-sales/billing-date` | PosSaleController@setBillingDate | yes |
| GET | `/api/pos-sales/summary-report` | PosSaleController@summaryReport | yes |
| GET | `/api/pos-sales/stock-products` | PosSaleController@stockProducts | yes |
| GET | `/api/pos-sales/barcode-lookup` | PosSaleController@barcodes | yes |
| GET | `/api/pos-sales/stock-rules` | PosSaleController@stockRules | yes |
| GET | `/api/pos-sales/grouped` | PosSaleController@groupedSummary | yes |
| GET | `/api/touch-sales/next-bill-no` | PosSaleController@touchSalesNextBillNo | yes |
| GET | `/api/touch-sales` | PosSaleController@touchSales | yes |
| GET | `/api/pos-old-sales/last-receipt` | PosSaleController@lastReceipt | yes |
| GET | `/api/pos-old-sales/lookup-sale` | PosSaleController@lookupSale | yes |
| GET | `/api/pos-old-sales/session-summary` | PosSaleController@sessionSummary | yes |
| GET | `/api/pos-old-sales/next-bill-no` | PosSaleController@nextBillNo | yes |
| GET | `/api/pos-old-sales/grouped` | PosSaleController@oldSalesGroupedSummary | yes |
| GET | `/api/pos-old-sales` | PosSaleController@posOldSales | yes |
| POST | `/api/pos-old-sales` | PosSaleController@storeLegacy | yes |
| GET | `/api/pos-returns/next-return-no` | PosReturnController@nextReturnNo | yes |
| GET | `/api/pos-returns/source-bill` | PosReturnController@sourceBill | yes |
| GET | `/api/pos-returns/source-by-barcode` | PosReturnController@sourceByBarcode | yes |
| GET | `/api/pos-returns/return-product-barcode` | PosReturnController@returnProductBarcode | yes |
| GET | `/api/pos-returns/credit-return` | PosReturnController@lookupCredit | yes |
| GET | `/api/pos-returns/grouped` | PosReturnController@groupedSummary | yes |
| GET | `/api/pos-returns` | PosReturnController@index | yes |
| POST | `/api/pos-returns` | PosReturnController@store | yes |
| GET | `/api/pos-returns/{id}` | PosReturnController@show | yes |
| GET | `/api/approvals/limits` | ApprovalController@limits | yes |
| PUT | `/api/approvals/limits` | ApprovalController@updateLimits | yes |
| GET | `/api/approvals/my-limit` | ApprovalController@myLimit | yes |
| PUT | `/api/approvals/pin` | ApprovalController@setPin | yes |
| POST | `/api/approvals/requests` | ApprovalController@requestApproval | yes |
| POST | `/api/approvals/pin-approve` | ApprovalController@pinApprove | yes |
| GET | `/api/approvals/requests/{id}` | ApprovalController@status | yes |
| POST | `/api/approvals/requests/{id}/withdraw` | ApprovalController@withdraw | yes |
| GET | `/api/approvals/inbox` | ApprovalController@inbox | yes |
| GET | `/api/approvals/pending-count` | ApprovalController@pendingCount | yes |
| POST | `/api/approvals/requests/{id}/approve` | ApprovalController@approve | yes |
| POST | `/api/approvals/requests/{id}/reject` | ApprovalController@reject | yes |
| GET | `/api/sales-on-approval/next-approval-no` | SalesApprovalController@nextApprovalNo | yes |
| GET | `/api/sales-on-approval/pending-count` | SalesApprovalController@pendingCount | yes |
| POST | `/api/sales-on-approval/{id}/accept` | SalesApprovalController@accept | yes |
| POST | `/api/sales-on-approval/{id}/reject` | SalesApprovalController@reject | yes |
| POST | `/api/sales-on-approval/{id}/bill` | SalesApprovalController@bill | yes |
| GET | `/api/sales-on-approval/grouped` | SalesApprovalController@groupedSummary | yes |
| GET | `/api/sales-on-approval` | SalesApprovalController@index | yes |
| POST | `/api/sales-on-approval` | SalesApprovalController@store | yes |
| GET | `/api/sales-on-approval/{sales_on_approval}` | SalesApprovalController@show | yes |
| GET | `/api/dealer-invoices/next-bill-no` | DealerInvoiceController@nextBillNo | yes |
| GET | `/api/dealer-invoice-returns/next-return-no` | DealerInvoiceController@nextReturnNo | yes |
| GET | `/api/dealer-invoice-returns/grouped` | DealerInvoiceController@returnsGroupedSummary | yes |
| GET | `/api/dealer-invoice-returns` | DealerInvoiceController@returnsIndex | yes |
| GET | `/api/dealer-invoice-returns/{id}` | DealerInvoiceController@returnShow | yes |
| POST | `/api/dealer-invoice-returns` | DealerInvoiceController@returnsStore | yes |
| GET | `/api/dealer-invoices/grouped` | DealerInvoiceController@groupedSummary | yes |
| GET | `/api/dealer-invoices` | DealerInvoiceController@index | yes |
| POST | `/api/dealer-invoices` | DealerInvoiceController@store | yes |
| GET | `/api/dealer-invoices/{dealer_invoice}` | DealerInvoiceController@show | yes |
| DELETE | `/api/dealer-invoices/{dealer_invoice}` | DealerInvoiceController@destroy | yes |
| GET | `/api/cash-openings/late-bills` | CashRegisterController@lateBills | yes |
| GET | `/api/cash-openings/billing-status` | CashRegisterController@billingStatus | yes |
| GET | `/api/cash-openings/meta` | CashRegisterController@openingMeta | yes |
| GET | `/api/cash-openings` | CashRegisterController@openingIndex | yes |
| POST | `/api/cash-openings` | CashRegisterController@openingStore | yes |
| GET | `/api/cash-closings/meta` | CashRegisterController@closingMeta | yes |
| GET | `/api/cash-closings/next-bill-no` | CashRegisterController@closingNextBillNo | yes |
| GET | `/api/cash-closings/opening-amount` | CashRegisterController@openingAmount | yes |
| GET | `/api/cash-closings` | CashRegisterController@closingIndex | yes |
| POST | `/api/cash-closings` | CashRegisterController@closingStore | yes |
| GET | `/api/settlements/next-settlement-number` | SettlementController@nextSettlementNumber | yes |
| GET | `/api/settlements/unpaid-bills` | SettlementController@unpaidBills | yes |
| GET | `/api/settlements/bill/{billNo}` | SettlementController@getBill | yes |
| GET | `/api/settlements` | SettlementController@index | yes |
| POST | `/api/settlements` | SettlementController@store | yes |
| GET | `/api/settlements/{id}` | SettlementController@getBill | yes |
| GET | `/api/sales-reports` | SalesReportController@index | yes |
| GET | `/api/sales-reports/store/{report}` | SalesReportController@storeReport | yes |
| GET | `/api/sales-reports/summary-layouts` | SalesReportController@summaryLayouts | yes |
| GET | `/api/sales-reports/summary/{dataset}` | SalesReportController@summary | yes |
| GET | `/api/sales-comparer` | SalesReportController@salesComparer | yes |
| GET | `/api/sales-vs-purchase` | SalesReportController@salesVsPurchase | yes |
| GET | `/api/sales-vs-stock` | SalesReportController@salesVsStock | yes |
| GET | `/api/sales-pivot` | SalesReportController@salesPivot | yes |
| GET | `/api/pos-sales` | PosSaleController@index | yes |
| POST | `/api/pos-sales` | PosSaleController@store | yes |
| GET | `/api/pos-sales/{pos_sale}` | PosSaleController@show | yes |
| PUT|PATCH | `/api/pos-sales/{pos_sale}` | PosSaleController@update | yes |
| DELETE | `/api/pos-sales/{pos_sale}` | PosSaleController@destroy | yes |
| GET | `/api/pos-sale` | PosSaleController@index | yes |
| POST | `/api/pos-sale` | PosSaleController@store | yes |
| GET | `/api/pos-sale/{pos_sale}` | PosSaleController@show | yes |
| PUT|PATCH | `/api/pos-sale/{pos_sale}` | PosSaleController@update | yes |
| DELETE | `/api/pos-sale/{pos_sale}` | PosSaleController@destroy | yes |

## Settings

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET|POST | `/api/local-server-config/test` | SettingsController@localServerTest | yes |
| GET|POST | `/api/local-server-config/test-cloud` | SettingsController@cloudServerTest | yes |
| GET|PUT | `/api/user-access/{id}/client-access` | UserAccessController@clientAccess | yes |
| GET | `/api/companies/subscription/status` | StoreController@subscriptionStatus | yes |
| POST | `/api/companies/subscription/notices/{id}/dismiss` | StoreController@subscriptionStatus | yes |
| GET | `/api/tenant/theme-history` | ThemeWorkspaceController@history | yes |
| DELETE | `/api/tenant/theme-history` | ThemeWorkspaceController@removeHistory | yes |
| DELETE | `/api/tenant/theme-history/{revisionId}` | ThemeWorkspaceController@removeHistory | yes |
| POST | `/api/tenant/theme-history/{revisionId}/restore` | ThemeWorkspaceController@restore | yes |
| GET | `/api/companies/{id}/theme-history` | ThemeWorkspaceController@history | yes |
| DELETE | `/api/companies/{id}/theme-history` | ThemeWorkspaceController@removeHistory | yes |
| DELETE | `/api/companies/{id}/theme-history/{revisionId}` | ThemeWorkspaceController@removeHistory | yes |
| POST | `/api/companies/{id}/theme-history/{revisionId}/restore` | ThemeWorkspaceController@restore | yes |
| GET | `/api/tenant/theme` | ThemeWorkspaceController@index | yes |
| PUT | `/api/tenant/theme` | ThemeWorkspaceController@update | yes |
| GET | `/api/tenant/theme-presets` | ThemeWorkspaceController@presets | yes |
| POST | `/api/tenant/theme-presets` | ThemeWorkspaceController@savePreset | yes |
| POST | `/api/tenant/theme-presets/{presetId}/apply` | ThemeWorkspaceController@applyPreset | yes |
| DELETE | `/api/tenant/theme-presets/{presetId}` | ThemeWorkspaceController@deletePreset | yes |
| GET | `/api/companies/{id}/theme` | SettingsController@getTheme | yes |
| PUT | `/api/companies/{id}/theme` | SettingsController@updateTheme | yes |
| GET | `/api/companies/{id}/theme-presets` | SettingsController@listThemePresets | yes |
| POST | `/api/companies/{id}/theme-presets` | SettingsController@saveThemePreset | yes |
| POST | `/api/companies/{id}/theme-presets/{presetId}/apply` | SettingsController@applyThemePreset | yes |
| DELETE | `/api/companies/{id}/theme-presets/{presetId}` | SettingsController@deleteThemePreset | yes |
| POST | `/api/companies/{id}/force-logout` | UserAccessController@forceLogout | yes |
| GET | `/api/companies/{id}` | StoreController@show | yes |
| PUT | `/api/companies/{id}` | StoreController@update | yes |
| DELETE | `/api/companies/{id}` | StoreController@destroy | yes |
| POST | `/api/companies` | StoreController@store | yes |
| GET | `/api/companies` | StoreController@index | yes |
| GET | `/api/admin/monitoring/companies` | StoreController@index | yes |
| POST | `/api/admin/notify` | SettingsController@notify | yes |
| GET | `/api/application-settings` | ApplicationSettingsController@index | yes |
| GET | `/api/change-log/options` | ChangeLogController@options | yes |
| GET | `/api/change-log/{id}` | ChangeLogController@show | yes |
| GET | `/api/change-log` | ChangeLogController@index | yes |
| GET | `/api/backups/overview` | BackupController@overview | yes |
| GET|POST|PUT | `/api/backups/settings` | BackupController@settings | yes |
| POST | `/api/backups/cloud-test` | BackupController@cloudTest | yes |
| GET|POST | `/api/backups/scheduled-run` | BackupController@scheduledRun | no |
| POST | `/api/backups/import` | BackupController@import | yes |
| GET | `/api/backups/{id}/download` | BackupController@download | yes |
| GET | `/api/backups/{id}/logs` | BackupController@logs | yes |
| POST | `/api/backups/{id}/restore` | BackupController@restore | yes |
| DELETE | `/api/backups/{id}` | BackupController@destroy | yes |
| POST | `/api/backups` | BackupController@store | yes |
| GET | `/api/printer-configs/resolve` | SettingsController@printerConfigsResolve | yes |
| GET | `/api/local-printer-service/meta` | SettingsController@localPrinterMeta | yes |
| GET | `/api/local-printer-service/installer` | SettingsController@localPrinterInstaller | yes |
| GET|POST|PUT | `/api/sales-customization` | SettingsController@salesCustomization | yes |
| GET|POST|PUT | `/api/sales-customisation` | SettingsController@salesCustomization | yes |
| GET | `/api/user-access/names` | UserAccessController@names | yes |
| GET | `/api/user-access/groups` | UserAccessController@groupsIndex | yes |
| POST | `/api/user-access/groups` | UserAccessController@groupsStore | yes |
| PUT | `/api/user-access/groups/{id}` | UserAccessController@groupsUpdate | yes |
| DELETE | `/api/user-access/groups/{id}` | UserAccessController@groupsDestroy | yes |
| GET | `/api/user-access/store-groups` | UserAccessController@storeGroupsIndex | yes |
| POST | `/api/user-access/store-groups` | UserAccessController@storeGroupsStore | yes |
| PUT | `/api/user-access/store-groups/{id}` | UserAccessController@storeGroupsUpdate | yes |
| DELETE | `/api/user-access/store-groups/{id}` | UserAccessController@storeGroupsDestroy | yes |
| POST | `/api/user-access/{id}/force-logout` | UserAccessController@forceLogout | yes |
| GET | `/api/user-access` | UserAccessController@index | yes |
| POST | `/api/user-access` | UserAccessController@store | yes |
| GET | `/api/user-access/{id}` | UserAccessController@show | yes |
| PUT | `/api/user-access/{id}` | UserAccessController@update | yes |
| DELETE | `/api/user-access/{id}` | UserAccessController@destroy | yes |
| GET | `/api/user-table-preferences/{tableKey}` | UserAccessController@getTablePreferences | yes |
| PUT | `/api/user-table-preferences/{tableKey}` | UserAccessController@updateTablePreferences | yes |
| GET | `/api/remote-support/config` | RemoteSupportController@config | yes |
| POST | `/api/remote-support/request` | RemoteSupportController@requestSession | yes |
| GET | `/api/remote-support/active` | RemoteSupportController@activeSession | yes |
| POST | `/api/remote-support/{id}/cancel` | RemoteSupportController@cancelSession | yes |
| GET | `/api/remote-support/sessions` | RemoteSupportController@index | yes |
| POST | `/api/remote-support/{id}/end` | RemoteSupportController@endSession | yes |
| GET | `/api/login-sessions` | LoginSessionController@index | yes |
| DELETE | `/api/login-sessions/user/{userId}` | LoginSessionController@destroyUser | yes |
| DELETE | `/api/login-sessions/{id}` | LoginSessionController@destroy | yes |
| GET | `/api/messaging-settings` | MessagingSettingsController@show | yes |
| PUT | `/api/messaging-settings/{channel}` | MessagingSettingsController@update | yes |
| POST | `/api/messaging-settings/{channel}/test` | MessagingSettingsController@test | yes |
| GET | `/api/report-schedules/options` | ReportScheduleController@options | yes |
| GET | `/api/report-schedules/runs` | ReportScheduleController@runs | yes |
| GET | `/api/report-schedules/groups` | ReportScheduleController@groups | yes |
| POST | `/api/report-schedules/groups` | ReportScheduleController@saveGroup | yes |
| PUT | `/api/report-schedules/groups/{id}` | ReportScheduleController@saveGroup | yes |
| DELETE | `/api/report-schedules/groups/{id}` | ReportScheduleController@destroyGroup | yes |
| GET | `/api/report-schedules` | ReportScheduleController@index | yes |
| POST | `/api/report-schedules` | ReportScheduleController@store | yes |
| PUT | `/api/report-schedules/{id}` | ReportScheduleController@update | yes |
| PATCH | `/api/report-schedules/{id}/active` | ReportScheduleController@toggle | yes |
| DELETE | `/api/report-schedules/{id}` | ReportScheduleController@destroy | yes |
| POST | `/api/report-schedules/{id}/send-now` | ReportScheduleController@sendNow | yes |
| GET | `/api/report-schedules/{id}/preview` | ReportScheduleController@preview | yes |

## Store

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/purchase-orders/suggestions` | PurchaseOrderController@suggestions | yes |
| POST | `/api/purchase-orders/generate` | PurchaseOrderController@generate | yes |
| POST | `/api/purchase-orders/{id}/approve` | PurchaseOrderController@approve | yes |
| POST | `/api/purchase-orders/{id}/cancel` | PurchaseOrderController@cancel | yes |
| POST | `/api/purchase-orders/{id}/close` | PurchaseOrderController@close | yes |
| GET | `/api/purchase-orders` | PurchaseOrderController@index | yes |
| POST | `/api/purchase-orders` | PurchaseOrderController@store | yes |
| GET | `/api/purchase-orders/{purchase_order}` | PurchaseOrderController@show | yes |
| PUT|PATCH | `/api/purchase-orders/{purchase_order}` | PurchaseOrderController@update | yes |
| DELETE | `/api/purchase-orders/{purchase_order}` | PurchaseOrderController@destroy | yes |
| GET | `/api/stock-outwards/destinations` | StockOutwardController@destinations | yes |
| POST | `/api/stock-outwards/{id}/receive` | StockOutwardController@receive | yes |
| POST | `/api/stock-outwards/{id}/cancel` | StockOutwardController@cancel | yes |
| GET | `/api/stock-outwards` | StockOutwardController@index | yes |
| POST | `/api/stock-outwards` | StockOutwardController@store | yes |
| GET | `/api/stock-outwards/{stock_outward}` | StockOutwardController@show | yes |
| PUT|PATCH | `/api/stock-outwards/{stock_outward}` | StockOutwardController@update | yes |
| DELETE | `/api/stock-outwards/{stock_outward}` | StockOutwardController@destroy | yes |
| GET | `/api/stock-audits` | StockAuditController@index | yes |
| POST | `/api/stock-audits` | StockAuditController@store | yes |
| GET | `/api/stock-audits/options` | StockAuditController@options | yes |
| PUT | `/api/stock-audits/settings` | StockAuditController@saveSettings | yes |
| GET | `/api/stock-audits/{id}` | StockAuditController@show | yes |
| GET | `/api/stock-audits/{id}/lines` | StockAuditController@lines | yes |
| POST | `/api/stock-audits/{id}/count` | StockAuditController@count | yes |
| POST | `/api/stock-audits/{id}/counts/{countId}/undo` | StockAuditController@undo | yes |
| POST | `/api/stock-audits/{id}/submit` | StockAuditController@submit | yes |
| POST | `/api/stock-audits/{id}/recount` | StockAuditController@recount | yes |
| POST | `/api/stock-audits/{id}/decide` | StockAuditController@decide | yes |
| POST | `/api/stock-audits/{id}/approve` | StockAuditController@approve | yes |
| POST | `/api/stock-audits/{id}/reverse` | StockAuditController@reverse | yes |
| POST | `/api/stock-audits/{id}/cancel` | StockAuditController@cancel | yes |

## Warehouse

| Method | Path | Controller action | Auth |
|---|---|---|---|
| GET | `/api/phone-upload/{token}` | PhoneUploadController@phoneInfo | no |
| POST | `/api/phone-upload/{token}` | PhoneUploadController@phoneStore | no |
| GET | `/api/transport-entries/next-lr-number` | TransportEntryController@nextLrNumber | yes |
| GET | `/api/transport-entries/duplicates` | TransportEntryController@duplicates | yes |
| POST | `/api/transport-entries/{id}/attachments` | TransportEntryController@storeAttachment | yes |
| DELETE | `/api/transport-entries/attachments/{attId}` | TransportEntryController@destroyAttachment | yes |
| GET | `/api/transport-entries/next-issue-number` | TransportEntryController@nextIssueNumber | yes |
| GET | `/api/transport-entries/next-receipt-number` | TransportEntryController@nextReceiptNumber | yes |
| GET | `/api/transport-entries/grouped` | TransportEntryController@groupedSummary | yes |
| GET | `/api/transport-entries` | TransportEntryController@index | yes |
| POST | `/api/transport-entries` | TransportEntryController@store | yes |
| GET | `/api/transport-entries/{transport_entry}` | TransportEntryController@show | yes |
| PUT|PATCH | `/api/transport-entries/{transport_entry}` | TransportEntryController@update | yes |
| DELETE | `/api/transport-entries/{transport_entry}` | TransportEntryController@destroy | yes |
| GET | `/api/invoices/grouped` | PurchaseInvoiceController@groupedSummary | yes |
| GET | `/api/invoices` | PurchaseInvoiceController@index | yes |
| POST | `/api/invoices` | PurchaseInvoiceController@store | yes |
| GET | `/api/invoices/{invoice}` | PurchaseInvoiceController@show | yes |
| PUT|PATCH | `/api/invoices/{invoice}` | PurchaseInvoiceController@update | yes |
| DELETE | `/api/invoices/{invoice}` | PurchaseInvoiceController@destroy | yes |
| GET | `/api/inventory-entries/grouped` | InventoryEntryController@groupedSummary | yes |
| GET | `/api/inventory-entries` | InventoryEntryController@index | yes |
| POST | `/api/inventory-entries` | InventoryEntryController@store | yes |
| GET | `/api/inventory-entries/{inventory_entry}` | InventoryEntryController@show | yes |
| PUT|PATCH | `/api/inventory-entries/{inventory_entry}` | InventoryEntryController@update | yes |
| DELETE | `/api/inventory-entries/{inventory_entry}` | InventoryEntryController@destroy | yes |
| POST | `/api/direct-purchases/bulk` | DirectPurchaseController@bulk | yes |
| POST | `/api/purchase-entry/bulk` | DirectPurchaseController@bulk | yes |
| GET | `/api/direct-purchases/grouped` | DirectPurchaseController@groupedSummary | yes |
| GET | `/api/direct-purchases` | DirectPurchaseController@index | yes |
| POST | `/api/direct-purchases` | DirectPurchaseController@store | yes |
| GET | `/api/direct-purchases/{direct_purchase}` | DirectPurchaseController@show | yes |
| PUT|PATCH | `/api/direct-purchases/{direct_purchase}` | DirectPurchaseController@update | yes |
| DELETE | `/api/direct-purchases/{direct_purchase}` | DirectPurchaseController@destroy | yes |
| GET | `/api/purchase-entry` | DirectPurchaseController@index | yes |
| POST | `/api/purchase-entry` | DirectPurchaseController@store | yes |
| GET | `/api/purchase-entry/{purchase_entry}` | DirectPurchaseController@show | yes |
| PUT|PATCH | `/api/purchase-entry/{purchase_entry}` | DirectPurchaseController@update | yes |
| DELETE | `/api/purchase-entry/{purchase_entry}` | DirectPurchaseController@destroy | yes |
| GET | `/api/barcodes/source-item` | BarcodeController@sourceItem | yes |
| PUT | `/api/barcodes/source-item` | BarcodeController@updateSourceItem | yes |
| GET | `/api/barcodes/physical-stock` | BarcodeController@physicalStock | yes |
| GET | `/api/barcodes/item-locator` | BarcodeController@itemLocator | yes |
| POST | `/api/barcodes/generate` | BarcodeController@generate | yes |
| GET | `/api/barcodes` | BarcodeController@index | yes |
| POST | `/api/barcodes` | BarcodeController@generateSingle | yes |
| GET | `/api/purchase-returns/stock-search` | PurchaseReturnController@stockSearch | yes |
| GET | `/api/purchase-returns/grouped` | PurchaseReturnController@groupedSummary | yes |
| GET | `/api/purchase-returns` | PurchaseReturnController@index | yes |
| POST | `/api/purchase-returns` | PurchaseReturnController@store | yes |
| GET | `/api/purchase-returns/{purchase_return}` | PurchaseReturnController@show | yes |
| PUT|PATCH | `/api/purchase-returns/{purchase_return}` | PurchaseReturnController@update | yes |
| DELETE | `/api/purchase-returns/{purchase_return}` | PurchaseReturnController@destroy | yes |
| GET | `/api/item-locator` | ItemLocatorController@index | yes |
| GET | `/api/warehouse-reports` | WarehouseReportController@index | yes |
| GET | `/api/warehouse-reports/data/{report}` | WarehouseReportController@report | yes |
| GET | `/api/warehouse-reports/summary-layouts` | WarehouseReportController@summaryLayouts | yes |
| GET | `/api/warehouse-reports/summary/{dataset}` | WarehouseReportController@summary | yes |
| GET | `/api/stock-analyzer` | WarehouseReportController@stockAnalyzer | yes |
| GET | `/api/stock-pivot` | WarehouseReportController@stockPivot | yes |
| GET|POST|PUT | `/api/warehouse-customisation` | WarehouseReportController@warehouseCustomization | yes |
| GET|POST|PUT | `/api/warehouse-customization` | WarehouseReportController@warehouseCustomization | yes |
