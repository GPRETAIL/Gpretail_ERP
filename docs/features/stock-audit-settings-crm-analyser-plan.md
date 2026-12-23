# Plan: Physical Stock Audit, CRM Analyser, Application Settings

Status: Physical Stock Audit and CRM Analyser are built. Application Settings is next. Researched 23 December 2026.

## What was compared

| | Odoo 19 | GoFrugal (GoSure, Retail CRM) | ERPNext | Quanto Retail |
|---|---|---|---|---|
| Who counts | Count requests given to a user | Manager assigns counts to staff by location or category | One document per count | Not described publicly |
| Hide system stock from the counter | Yes, a choice on each request | Not stated | No separate count step described | Not described |
| Billing during the count | Asks before applying if stock moved after the count | Yes; sales and returns during the audit are flagged | Difference worked out at the posting time | Not described |
| Review before stock changes | Yes (Apply) | Yes: manager reviews, asks for a recount, confirms | Yes (Submit) | Not described |
| Items nobody counted | Can be set to zero | Listed as pending; can be set to zero together | Not covered on the page read | Not described |
| Undo | Reverts with a new entry; history is kept | Not stated | Not covered on the page read | Not described |
| Customer analysis | Add-on apps | 25+ customer reports, groups from purchase history, SMS win-back campaigns | Not checked | Segmentation, purchase history, SMS and email campaigns |
| Settings | Page could not be read | Not checked | One page per module, in tabs, each setting explained | Not described |

Shopify's published customer grouping was also read, because it gives exact rules. Each customer is scored 1 to 5
on how recently, how often and how much they buy, compared with the store's other customers.

Limits: these are public pages, not trials of the products. Two GoFrugal articles and Odoo's POS settings page could
not be read. Quanto's site only lists features, so its screens could not be compared.

## 1. Physical Stock Audit (build first)

What exists: tables, an API, a report and dashboard figures. There is no screen, and the API is not safe to use as it is:

- It sets stock to the counted number. A sale made between counting and saving is wiped out.
- The system quantity comes from the browser, not from the server.
- Deleting an audit puts back the old quantity, which wipes out every sale since then.
- Stock changes at once. There is no review or approval.

How it will work:

1. **Start**: choose the whole store, or brands, categories or sections. Racks are not offered because the app does not record which rack an item is in. Hide system stock from counters (on by default).
2. **Count**: scan or type, on a PC or a phone. Several people can count together. Each scan is saved with its time.
   Billing continues.
3. **Review**: Matched, Short, Excess and Not counted, with quantity and value. Ask for a recount of chosen items.
4. **Approve**: supervisor or above, with a reason for differences. Stock is changed by the difference, never overwritten:
   `difference = counted - (system stock at the moment that item was counted)`.
   An item sold or returned during the count is marked for a second look.
5. **Undo**: a reversing entry. An approved audit is never deleted.

Not counted items stay unchanged unless the approver chooses to set them to zero.

Technical: new columns on `physical_stocks` (scope, blind count, approver, approval time) and a `physical_stock_counts`
table (one row per scan: who, when, quantity). `StockService::adjust` replaces `setAbsolute`. The current create and delete
endpoints are closed to direct stock changes. The existing report, dashboard and alerts keep working.

Accounts: no new voucher is needed. Profit and loss values closing stock from the stock records, so an approved shortage
lowers profit by itself.

Later, not in the first version: repeat counts on a schedule, and counting without a connection.

## 2. CRM Analyser

Built. Before it, the CRM dashboard showed four group counts from bills of every status, but not who was in them. Both screens
now use `CustomerAnalyser`, and each store can set the days and bills of its groups (Rules, for managers and admins).

How it works:

- **Groups**: New, Active, Loyal, Champions, Needs attention, At risk, Lost, One bill only. Rules are shown on the page.
- **Customer list** for each group: last visit, number of bills, total spent, average bill, usual gap between visits, points.
  Opens the customer's profile. Exports to Excel.
- **Returning customers by month**: of those who first bought in a month, how many came back in each later month.
- **Lists to act on**: no visit in 60, 90 or 180 days; birthdays and anniversaries; points about to expire.

Technical: one service used by this page and the CRM dashboard, reading completed bills less returns.

Not included: sending offers by SMS or WhatsApp. That needs templates approved by the carrier and Meta, and customer consent,
which the app does not record today.

## 3. Application Settings

What exists: settings are spread over Sales Customisation, Warehouse Customisation, Loyalty, Payroll, Attendance, Messaging
and Printing. Each already has its own page and its own permission.

How it will work: one page with a search box and a tab per module (Sales, Warehouse, CRM, HR, Printing, Messaging), as
ERPNext does. Each setting shows its current value, one line of explanation, and a link to change it on its own page.
It also shows who last changed a setting and when, for changes made after this is released.

It will not keep a second copy of any setting, so two pages can never disagree.

## Order

1. Physical Stock Audit: it corrects real stock, and carries the most risk, so it gets the most testing.
2. CRM Analyser: read only.
3. Application Settings: mostly brings together what exists.

Each is a separate commit and a separate push. Both sites update on each push to main, so a page stays hidden from the menu on
the real shop until it has been tried on the dev site.
