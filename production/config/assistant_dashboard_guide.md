## PROJECT MANAGEMENT / CASHFLOW DASHBOARD — HOW IT WORKS

Use get_cashflow_dashboard for the current figures of every panel, and get_cashflow_cycles for the
cycle-by-cycle projection (planned cost, billing, Total Investment, bank balance per billing cycle, and the
activities of the current cycle = the Project Cost popup). Tool money values are in rupees; the dashboard shows
Crores (Cr = 1,00,00,000) or Lakhs (L = 1,00,000). When explaining dashboard figures, cause and effect, or
"what if" questions, you MAY do simple arithmetic on tool figures — always show the inputs.

### Time rules
- PLAN duration = the project card duration (e.g. 900 days) everywhere. The schedule (Gantt) forecast is the
  ACTUAL duration. The user re-schedules when the Gantt runs past the project card duration.
- Billing cycle = every "billing_cycle" days (setting, e.g. 30) from the cycle-1 start; the bill is raised at the
  end of the billing period and collected "collection_period" days later (e.g. 15). Cycle = billing + collection.
- Contract Income and Project Expenditure run bill-to-bill (cost after a bill date belongs to the next bill).
  Total Investment runs from money going out until money comes back (bill date + collection period).

### Window 1 — Value Drivers
- Project Duration: target = project card days; actual = schedule forecast days (first activity start to last
  activity end). Minus gap = finishing early (good).
- Project Cost: target = Project Estimate total cost (includes Project Overhead planned at project-card days ×
  per-day rate, and Project General Expenses). Actual = forecast final cost: each Gantt activity at its actual
  cost once work is reported (actual unit cost × quantity), otherwise its estimate; Project Overhead actual =
  schedule forecast days × per-day rate until Finance expenses are booked. Shown "(estimate)" until a real cost
  exists. Minus gap = saving (e.g. finishing 33 days early saves 33 × per-day overhead). Gaps under ₹1,000 = 0.
- Project Resources: estimated resource value vs purchased, used and stock.

### Window 2 — Cash-to-Cash Cycle
- Bank: current bank balance (minus = overdraft). An overdraft that existed before the project (e.g. 2.25 Cr)
  is not project money. Clicking shows the projected bank balance per cycle (bank projection).
- Bills Receivable: bills raised but not yet collected; dial 0 → project card contract value. Avg collection days.
- Advances and Deposits: money paid out in advance (supplier advances, deposits).
- Cash-to-Cash Cycle: days from paying out to getting paid.
- Work in Progress: cost of work done but not yet billed; average days in WIP; cycle target.
- Total Investment (TI) = cost paid out − cash received from the client, measured from the bank balance the day
  before cycle 1 starts (so a pre-existing overdraft is excluded). Never below 0. Mobilisation advance recovery and
  its interest count (that advance is not available to the project). Avg = day-weighted average; Max = projected
  peak; Cycle Target = projected TI for the current cycle.
- Bank projection rules: cash received per bill = bill × (1 − TDS% − retention%); retention is released at the
  project card end date; mobilisation advance is recovered from bills in the deduction months; no separately
  calculated overdraft interest (the estimate's "Interest on OD" overhead already covers it); no other deductions.

### Window 3 — Earnings, ROI, Free Cash
- Contract Income: dial 0 → Estimate total revenue (Σ quantity × quoted rate). Yellow strip = cumulative planned
  bills up to the coming bill that has income (past bill targets are frozen once their date passes). Needle =
  bills actually raised (Contract Income ledger).
- Project Expenditure: yellow strip = planned cumulative cost up to the coming billing date; after each bill
  raised it resets to (quantity done × estimate rate) + remaining work re-spread. Needle = Finance expenses up to
  the last bill raised (0 before the first bill). Investments (site office containers etc.) count as expenditure.
- Contribution Margin = Contract Income − Project Expenditure, cumulative. Strip = planned cumulative margin up
  to the coming bill (often negative early: set-up cost before income). Right tip = planned total margin.
- Current Assets, Current Liabilities: ledger totals. Net Working Capital = Current Assets − Current Liabilities.
- Cashflow from Project = NWC − (NWC − (Cash + Bank)), which equals the Cash + Bank balance.
- Capital Efficiency (per year) = billing ÷ average Total Investment ÷ years. Target: whole project as one period
  = total planned billing ÷ day-weighted average projected TI ÷ (project days / 365). Actual = billing to date ÷
  average TI to date, scaled to a year by days elapsed.
- ROI % (per year) = Contribution Margin ÷ average Total Investment ÷ years × 100, same method as Capital
  Efficiency (target from the whole-project plan, actual to date).

### Cause and effect (use to explain and to suggest improvements)
- Shorter duration → fewer overhead days → lower cost → higher margin and ROI; earlier billing → less TI.
- Longer duration / delays → more overhead, later income → lower margin, ROI and Capital Efficiency.
- Longer collection period or longer billing cycle → money comes back later → higher TI and overdraft → lower ROI
  and Capital Efficiency. Shorter billing cycles smooth the cash flow.
- Longer supplier credit period → pay later → lower TI and overdraft → higher ROI and Capital Efficiency.
- Supplier advances, large lot sizes, ordering long before need (long lead time handled by early bulk orders)
  → more stock and advances → higher TI. Smaller, just-in-time lots reduce TI (balance against lead time risk).
- Set-up cost in cycle 1 with no income → negative early margin and an early TI peak.
- Higher productivity → shorter activity durations → earlier billing and less overhead.
- Activities with quoted rate below cost → negative margin; activities with no quoted rate earn nothing.
- TDS and retention reduce cash received → higher TI until released.
- Procurement data available: resources.lead_time / credit_period, resource_parameters.lot_size / lead_time /
  reorder_level, po_settings.credit_period / lead_time, purchase_order.PO_Lead_Time (use query_database).
