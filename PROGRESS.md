# EventSaaS progress

The one plan for this project: what works, what is missing, and what comes next. Last updated 26 December 2026.

**Goal:** a system where event service providers run their business, keep proper books and book each other. Many businesses share it, and none can see another's private information.

**Now:** phase 1, bookkeeping, is built and waiting for review. **Next:** phase 2, operations.

| Phase | Status |
|---|---|
| 0. Foundation | Done, merged 26 December 2026 |
| 1. Bookkeeping | Built, in review |
| 2. Operations | Next |
| 3. Booking between businesses | Not started |
| 4. Notifications and reminders | Not started |
| 5. Reports | Not started |
| 6. Look, ease of use and accessibility | Started in phases 0 and 1 |
| 7. Security hardening | Isolation done in phase 0, the rest not started |
| 8. Launch | Not started |

## How this file is kept

- Tick a line only when it works in the app from start to finish and a test or a check in the browser has shown it. A page or a table that exists is not enough.
- Work from the top down. Each phase is one or more pull requests, and each pull request updates this file.
- When a gap is found, add it to the phase it belongs to.
- `toDo.md` is the original build list. It ticks some things that turned out to be missing, so this file replaces it.

## 0. Foundation

- [x] One business cannot read or change another's records, enforced in the session, the actions and the database
- [x] One sign-in page for directors, owners and staff
- [x] Landing page, designed in Doop
- [x] Accessibility options: text size, contrast, motion, font, link underlines
- [x] Automated isolation test

## 1. Bookkeeping

Money in
- [x] Invoices can be drafted, edited, issued and cancelled, and are numbered in order
- [x] An invoice can be made from a booking
- [x] Recording a payment updates the invoice and makes the receipt, in one step
- [x] A payment larger than the balance is refused, and pressing the button twice records it once
- [x] A wrong payment is cancelled with a reason and stays on record
- [x] Old receipts that never counted as payments are listed so they can be checked

Money out
- [x] Expenses by category, linked to a booking when they belong to one
- [x] What is still owed to businesses that items were hired from

The books
- [x] Money overview: in, out, what is left, who owes, what each event earned
- [x] Customer statement
- [x] Cash book and unpaid invoices as files for an accountant
- [x] Printed invoice, receipt and statement

Stock
- [x] Stock leaves when a booking goes out and comes back when the return is counted
- [x] Damaged and missing items are counted separately and are not hired out again

Later, if businesses ask for it
- [ ] Credit notes and refunds
- [ ] Tax settings and a tax report
- [ ] Opening balances for a business moving from paper
- [ ] Customer deposits held before an invoice exists

## 2. Operations

- [ ] Assign workers to a booking, and see who is already busy that day
- [ ] Dispatch list: what leaves, who takes it, when
- [ ] Mark items hired from another business as returned to it
- [ ] Charge a customer for damaged or missing items
- [ ] Repair damaged stock, find missing stock, or write it off
- [ ] Close a worker accountability issue
- [ ] Edit a customer, and show who is a repeat customer
- [ ] Calendar shows returns, workers and payments due as well as bookings

## 3. Booking between businesses

Today the marketplace has listings, likes, comments and one-way messages.

- [ ] Ask another business for items or services on a date
- [ ] The other business accepts, declines or offers a different price
- [ ] An accepted request makes a booking for one side and a hired item for the other, with only the shared details visible to both
- [ ] Availability on listings, without showing stock counts or customers
- [ ] Two-way conversations
- [ ] Ratings after a completed job
- [ ] Isolation tests for everything two businesses share

## 4. Notifications and reminders

Today only subscription reminders are sent.

- [ ] In-app notices for messages, requests, support replies and stock running low
- [ ] Reminders for coming events, overdue returns and unpaid invoices
- [ ] Email for the important ones, with a choice to turn each off
- [ ] SMS or WhatsApp (needs a provider account and a budget)

## 5. Reports

Today reports are counts and top lists, and the "smart suggestion" is fixed text.

- [ ] Income, expenses and profit by month, item, service and customer
- [ ] How often each item is out, and which ones earn nothing
- [ ] Suggestions worked out from the business's own figures
- [ ] Export every report

## 6. Look, ease of use and accessibility

- [x] Finance and return pages work on a phone and in light and dark themes
- [ ] Design the main in-app pages in Doop, then bring the app to match
- [ ] Bookings: one form for the booking with its items and services, instead of four buttons
- [ ] One customer picker instead of a search box above a list
- [ ] Dashboard shows what needs doing today
- [ ] Every form field has a proper label, and every page works with only a keyboard
- [ ] Check the whole app against WCAG 2.2 AA
- [ ] First-time guide for a new business

## 7. Security hardening

- [x] Tenant isolation, sign-in attempt limits, one-time form tokens
- [ ] Check every write action against a locked or expired business. Settings, categories, messages and broadcasts are known to skip it
- [ ] Remove uploaded profile photos from the public repository (the owner's decision)
- [ ] Uploads: check type and size everywhere, and serve private files only to their business
- [ ] Two-step sign-in for directors and owners
- [ ] Review of every action's permission

## 8. Launch

- [ ] Hosting, domain and HTTPS
- [ ] Automatic backups, and one restore tried for real
- [ ] Working email for password resets
- [ ] Subscription payments
- [ ] Terms and privacy policy
- [ ] Tests run by themselves on every pull request
- [ ] Trial with one or two real businesses
