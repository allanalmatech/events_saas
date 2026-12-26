-- Earlier payments were taken off the balance twice. The balance is always
-- the total less what has been paid, so it can be rebuilt from those columns.
UPDATE invoices
SET balance_amount = GREATEST(total_amount - amount_paid, 0)
WHERE invoice_status <> 'void'
  AND balance_amount <> GREATEST(total_amount - amount_paid, 0);
