![TradeKeeper](https://solidexile.github.io/tradekeeper/poster.jpg)

# TradeKeeper

TradeKeeper is an ERP + POS system I built on my own for small businesses in Lebanon. It does sales, a point of sale counter, stock across multiple warehouses, purchasing, full double-entry accounting with VAT, three currencies (USD, LBP, EUR) and payroll. It runs on the shop's own computers, not in the cloud, because here the internet and the power both go out and a shop can't stop selling when that happens. It's installed at its first customer.

The full project is private since it's a paid product, so this repo has some of the core files, cleaned up a bit and cut down where they were long. If you want to see more I'm happy to go through the rest on a call.

Tour of the app: https://solidexile.github.io/tradekeeper/tour.html

Built with PHP 8.3, Laravel 13, Filament 5 for the admin screens, and PostgreSQL (SQLite for small installs). Around 60k lines and 59 migrations.

## How an invoice goes through the system

Most modules meet when an invoice is issued, so that's the easiest way to read the code. `DocumentWriter::issue()` runs it:

1. Checks the invoice is valid, and runs credit control. If the customer is over their limit the sale is blocked unless someone overrides it and writes a reason.
2. Gives it a number. Numbers are only taken here, so a draft that gets deleted or a sale that gets blocked never leaves a gap.
3. `DocumentPoster` turns it into a journal entry: debit the customer's receivable, credit sales income and VAT payable.
4. `StockPoster` takes the stock out through `StockService` (FIFO or weighted average, per warehouse) and posts the cost of sales: debit COGS, credit inventory.
5. Commission for the salesperson, a webhook, and an audit log entry.

Both journal entries go through `JournalPoster`, which is the only class allowed to write to the ledger.

```
Invoice issued
  -> DocumentWriter::issue
       -> CreditControl, numbering
       -> DocumentPoster ---------> JournalPoster   (Dr Receivable / Cr Sales, VAT)
       -> StockPoster -> StockService (FIFO layers)
                      ----------> JournalPoster   (Dr COGS / Cr Inventory)
       -> CommissionService, webhooks, audit log

Offline till -> PosSyncService -> DocumentWriter::issue   (same path as above)
Month end    -> FxRevaluationService -> JournalPoster
Year end     -> YearEndCloser        -> JournalPoster
```

For example, 2 ball valves at 14.75 with 11% VAT gives two entries:

```
Invoice INV-0102                    Cost of sales INV-0102
  Dr Receivable      32.75            Dr COGS          18.20
    Cr Sales             29.50          Cr Inventory       18.20
    Cr VAT payable        3.25
```

I keep revenue and cost as two separate entries so that if a cost gets corrected later, the entry that matches the customer's invoice never changes.

## The files

**src/Ledger/JournalPoster.php**
Everything that touches money goes through here. It refuses an entry if debits and credits don't match exactly, refuses posting into a closed month, and never edits or deletes a posted entry. To fix a mistake you reverse it, so the history stays complete. Entry numbers have no gaps per company. I lock a counter row to get the next number. The first version used MAX() and it broke on PostgreSQL, and under SQLite two invoices at the same moment could get the same number.

**src/Sales/DocumentWriter.issue.php**
The issue flow described above, all in one transaction, so if any step fails nothing is half saved.

**src/Ledger/DocumentPoster.php**
Builds the invoice's journal entry. For foreign currency invoices, converting each line separately can be off by a cent from the converted total, so the receivable is taken as correct and the difference goes to a rounding account. Voiding an invoice reverses the entry, puts the stock back at the cost it left at, and takes back the commission.

**src/Inventory/StockPoster.postSale.php** and **StockService.fifo.php**
Stock is kept in cost layers per warehouse. A sale eats the oldest layers first (or uses the average if the company picked that). Layers are locked while being used so two tills can't take the same stock. If a till sells more than the system thinks is there (two offline tills selling the last unit), the sale still goes through and the shortfall is flagged instead of blocked, because the customer already left with it.

**src/Pos/PosSyncService.php**
Tills keep working with no internet and send their sales later in batches. Every sale has an ID made on the till, so if the upload is retried the customer isn't charged twice. Each sale is saved on its own, so one bad sale doesn't block the rest. The sale is dated when it happened, not when it synced, and the price on the receipt is the price that gets recorded.

**src/Ledger/FxRevaluationService.php**
At month end, open invoices and bills in foreign currency are revalued at the closing rate and the difference goes to unrealised gain or loss. It reverses the next day so it doesn't get counted twice when the invoice is actually paid.

**src/Ledger/YearEndCloser.php**
Closes the year: moves income and expenses into retained earnings and locks the months so nobody can change a year that's already been reported.

## A few rules I kept across the whole system

- Money is stored as integers in the smallest unit, never floats.
- Nothing in the ledger gets edited or deleted, only reversed.
- System accounts are found by their role, not their account number, so a business can renumber its chart of accounts however it wants.
- Losing the internet is treated as normal. Tills, branches and stock all expect it and sync safely after.

Hassan Moubarak, hwmoubarak@gmail.com, [LinkedIn](https://www.linkedin.com/in/hassan-moubarak-2a3459319/)
