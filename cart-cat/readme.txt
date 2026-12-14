=== Cart Cat ===
Requires at least: 6.5
Requires PHP: 8.1
Requires Plugins: woocommerce
Tested up to: 7.1
Stable tag: 0.1.26

Prepare WooCommerce customer orders with store pricing, fulfillment, tax, and Square payment.

== Description ==
Cart Cat is a staff-only order preparation screen for WooCommerce administrators and shop managers. It supports customer lookup from Woo and Square, non-ticket products and required add-ons, role and case pricing, per-item percentage discounts and custom unit prices, a cart-wide discount, winery pickup, eligible shipping, invoices, and Square card payment.

Install the supplied Quantity Crab and SquareWooSync compatibility changes before enabling payments. Use HTTPS and validate in a Square Sandbox staging environment before production release. Full installation and validation notes are included in the delivery bundle.

== Changelog ==

= 0.1.26 =
Cards on file mark the customer's On Cloud Wine default club card with a "default" badge.

= 0.1.25 =
Ship items without wine properly. UPS quotes for packages without wine no longer add an adult signature and use the boxes in Cart Cat Settings instead of wine shippers. Wine shipments are unchanged.
Add live USPS rates through the store's Shippo account for orders without wine (add "USPS (Shippo live rates)" to a shipping zone).
Products missing weight or size are quoted with their Catalog Canary rule sizes. If none applies, a configurable "Shipping (estimate)" charge ($15 by default) is offered and the order is noted for staff.
Cart Cat shows the On Cloud Wine shipping box for each order and lets staff choose another box or a custom package. For a custom package, staff can enter its size and total weight so UPS and USPS quote that exact package; the size is noted on the order for On Cloud Wine. Staff can enter missing weight and size and save them to the product without leaving Cart Cat.
Bundles that contain wine count as wine: they keep the adult signature, are never offered USPS and never get the shipping estimate. Shipping details list a bundle's items that are missing a size.
Staff can take a Cart Cat payment on a card reader (Tap or Dip) from On Cloud Wine. Cart Cat prepares the Square order and checks the reader's payment against it before marking the order paid. A reader payment that never completes is cancelled in Square, so no later charge can land on it, and the order can then be paid another way.
Product search takes an optional limit (up to 100) so On Cloud Wine can look past the first 30 matches. Cart Cat's own search still shows 30.

= 0.1.24 =
Add fixed Bundle Bee products to staff orders. Validate constituent stock and apply wine shipping rules to the bottles inside each bundle.
Rate bundles in UPS using the individual bottles and their shipping dimensions. Staff still add and edit the bundle as one product.

= 0.1.23 =
Add Form Orders with reusable order patterns, drag reordering, numbered and letter keyboard shortcuts, and confirmation after each successful product add. Start the next customer from the same pattern.
Edit products and quantities in the Order summary on both order screens. Enter separate Staff Notes and a Note to customer. Save as draft prompts for an optional name.

= 0.1.22 =
Add products immediately when no options are needed. Add space above Order type and hide the delivery selector when pickup has a single option.

= 0.1.21 =
The percentage editor starts at the line's current discount. A new percentage sets the total discount on the automatically priced product, including its cart-wide discount. Existing saved price adjustments retain their pricing until edited.
Product search keeps the query and matching products visible after you add an item, so you can add several items from the same search.
Use Comp shipping to waive the selected shipping service's charge and shipping tax. The carrier service stays on the order and the selection carries through saved drafts.

= 0.1.20 =
On Cloud Wine can resend a proposal, correct the order email address, and review the Cart Cat payment deadline.

= 0.1.18 =
Edit individual cart lines to apply a percentage discount or set a custom unit price. Restore automatic pricing with Reset price. Drafts and prepared orders retain item adjustments.

= 0.1.17 =
Choose Regular Order, SOMMinar Order, or Club Order in Cart Cat and on existing Cart Cat orders in WooCommerce. The Club label appears in On Cloud Wine while the order keeps its Cart Cat payment and fulfillment workflow.

= 0.1.16 =
Match every customer search word before limiting results and accept verified canonical Square merge responses. Include the SOMMinar Order checkbox pill below pickup and shipping, with its duotone graduation-cap icon.
= 0.1.15 =
Use the customer account’s verified Square link for cards on file. Keep duplicate email profiles from replacing linked accounts, verify merge aliases, and require review of conflicting or unavailable links.

= 0.1.14 =
Move the SOMMinar Order checkbox below the pickup and shipping choices and style it as a pill with a duotone graduation-cap icon.


= 0.1.13 =
Add the SOMMinar order option, retain it through saved drafts, order review and payment retries, and tag prepared orders for Pick Up Pelican display and filtering.

= 0.1.12 =
Accept Square gift cards in staff and customer payment forms, with multiple gift cards and a card or wallet remainder. Reserve funds until the full order can be captured, recover interrupted payments, cancel unused authorizations and refund across the original payment sources.
= 0.1.11 =
Save unfinished orders as shared, searchable drafts and reopen them without reserving stock. Add Google address search and optional UPS address validation with reviewed corrections. Capture separate shipping-recipient email and phone, retain purchaser billing for payment emails, and supply recipient contacts to recognized Shippo exports. Preserve one-order preparation and safe retries across draft edits and staff sessions.

= 0.1.10 =
Link new Square sales to the SWS product catalog, preserve product quantities and discounts, and separate tax, postage and fees. Verify exact order components before charging and coordinate tracked stock through SWS without a duplicate Woo deduction. Existing paid sales and in-flight payment attempts retain their original behavior.

= 0.1.9 =
Simplify customer provider badges and quantity fields, add pickup/shipping icons, and hide complimentary pickup prices in delivery choices. Prepare with the default stock hold; choose an email hold before confirming the recipient. Add an explicit option to show order notes to the customer, preserving private note history.

= 0.1.8 =
Add private staff order notes, a search-first customer flow with optional billing, button-style billing and discount controls, a plum-to-rose logo and scoped Font Awesome field/provider icons. Preload a staff-only product index for faster search while validating current configuration, stock and prices before adding and preparing. Remove the header New order button; retain post-completion new-order actions.

= 0.1.7 =
Match customer payment thumbnails to their white cards. Show named discounts in payment invoices, use a separate branded payment button, and title payment requests Complete Your Purchase (Order #XXXX).

= 0.1.6 =
Add a per-order stock-hold slider from 15 minutes to 7 days, with saved payment deadlines, consistent native stock reservations and clear expiry messages. Email resends keep the original deadline.

= 0.1.5 =
Center the customer payment page, display original prices and named savings, and offer supported Apple Pay/Google Pay wallets through the shared Square service. Confirm accepted payment emails in a success dialog, preserve the awaiting-payment state when reopened, and add clear New order controls.

= 0.1.4 =
Suppress 1Password suggestions on staff customer-entry, address and product-option fields while preserving normal typing, lookup prefill and email validation.

= 0.1.3 =
Name Addify and Quantity Crab savings, remove obsolete option prompts and the admin payment-page link, group saved cards with the payment choices, and style customer payment with product images and clearer pickup details. Hide the internal payment-method label in customer totals and emails.

= 0.1.2 =
Separate payment review with Back to edit the same unpaid order, exclude wine Glass variations, select sole options, distinguish discounted prices, explain missing UPS package data, verify merged Square customer cards, and name applied discounts in order notes.

= 0.1.1 =
Reduce redundant quote refreshes, display billing addresses with an edit control, clarify discount and email controls, and reuse the existing Square card SDK on customer payment pages.

= 0.1.0 =
Initial local release candidate.
