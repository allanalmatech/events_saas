# EventSaaS progress

The one plan for this project: what works, what is missing, and what comes next. Last updated 29 December 2026.

**Goal:** a system where event service providers run their business, keep proper books and book each other. Many businesses share it, and none can see another's private information.

**Now:** phases 2 and 3, operations and booking between businesses, are built and waiting for review. **Next:** phase 4, notifications and reminders.

| Phase | Status |
|---|---|
| 0. Foundation | Done, merged 26 December 2026 |
| 1. Bookkeeping | Done, merged 26 December 2026 |
| 2. Operations | Built, in review |
| 3. Booking between businesses | Built, in review |
| 4. Notifications and reminders | Next |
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

- [x] Assign workers to a booking with a duty, and see who is already busy that day
- [x] Dispatch list for a day: what leaves, who takes it, where it goes. It prints, and "Send out" moves the stock and signs the team out
- [x] A date items are due back, which keeps the stock reserved until then
- [x] Mark items hired from another business as given back to it
- [x] Charge a customer for damaged or missing items, kept apart from the hire itself
- [x] Repair damaged stock, find missing stock, or write it off
- [x] Close a worker issue with a note
- [x] Edit a customer, and show who is a repeat customer
- [x] Calendar shows items due back, payments due and teams as well as events

Later, if businesses ask for it
- [ ] Casual workers who have no account
- [ ] Pay owed to workers, worked out from the events they did

## 3. Booking between businesses

- [x] Ask another business for items or services on a date
- [x] The other business accepts, declines or offers a different price
- [x] An accepted request makes a booking for one side and a hired item for the other, with only the shared details visible to both
- [x] Availability on listings, without showing stock counts or customers
- [x] Two-way conversations
- [x] Ratings after a completed job
- [x] Isolation tests for everything two businesses share
- [x] Listings can be edited and hidden, and can show a price and a smallest order

Later, if businesses ask for it
- [ ] Hires between businesses that keep books in different currencies
- [ ] Change the days or quantities of a request without sending a new one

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
- [x] Text typed into a booking can no longer run as code on the calendar, which directors also see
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
