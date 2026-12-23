# LibreRFQ – Quick start

LibreRFQ adds quotation requests and PDF offers to an existing WooCommerce shop. Customers can buy available products as usual or request an offer for a larger quantity. Shop staff can also prepare offers for customers who contact them directly.

It is designed for small independent shops with limited stock, made-to-order products and recurring quotation requests. LibreRFQ will remain free to use and open source forever.

The examples below use a demonstration shop and fictional customer data. LibreRFQ supports English and German, with additional languages available through WordPress translation catalogs.

## 1. Install and configure

1. Install and activate WooCommerce in WordPress. Configure your shop currency, taxes and shipping zones.
2. Download `librerfq-1.0.0-rc.1.zip` from the LibreRFQ GitHub release. In WordPress, choose **Plugins → Add New → Upload Plugin**, select the ZIP and activate LibreRFQ.
3. Open **LibreRFQ** in the WordPress administration menu. Configure the following settings.

![LibreRFQ administration menu with Requests and Settings](images/03-menu.png)

| Setting | What to configure |
| --- | --- |
| Quote delivery | Notification address, default terms, validity and eligible shipping countries |
| Email templates | Customer acknowledgments, shop notifications and offer messages |
| Quote buttons | Button text, hint and colors |
| Numbering | Reference format and revision numbering. Choose the initial seed before accepting requests. |
| Quote layout | Seller details, logo, paper size, header and footer |

Start with manual offers. Test email delivery and the PDF layout before enabling automatic offers.

## 2. Receive a quotation request

Customers can add items to the quotation list on a product page, including quantities above current stock. The normal WooCommerce cart remains available for purchases.

![Product-page quotation button and requested quantity](images/01-product-request.png)

The customer opens the quotation request form, reviews the quantities, enters contact and address details and submits the request. Both the customer and shop receive an acknowledgment. Submission does not place an order.

![Requested items in the quotation form](images/02-request-items.png)

For requests received by phone or email, use **LibreRFQ → Requests → Create manual request**. You can include catalogue products and free line items, such as a service.

## 3. Prepare the offer

Open the request in **LibreRFQ → Requests**. Check the addresses, requested quantities and availability. Use **Edit contact** for corrections and **Create quote** to open the first draft.

![Request details with contact, addresses and review controls](images/04-request-review.png)

Adjust quantities, net unit prices, discounts and VAT for each item. Add catalogue products or free line items if required. The original requested items remain available in the expandable section below the editor.

![Quote draft with editable item quantities, net prices, discounts and VAT](images/05-quote-items.png)

Enter shipping costs, shipping VAT, validity, payment terms and lead time. **Apply shop prices and rates** can calculate supported WooCommerce prices, tax and shipping for a saved draft. Review the result before issuing the offer. Use the language tabs to enter translated terms and product names.

![Quote conditions with pricing, shipping and language tabs](images/06-quote-terms.png)

Save the draft and review its totals. Missing required fields are linked to their input controls. Once all required details are saved, confirm and finalize the offer.

## 4. Send and revise the offer

Under **Customer communication**, select the language or languages, confirm that you have reviewed the offer and send it. Customers receive PDF attachments and a signed link to accept or decline the quotation. You can also view or download the PDFs from the selected revision.

![Customer communication with selectable PDF languages](images/07-send-quote.png)

![Example English quotation PDF with net, VAT and gross totals](images/08-quotation-pdf.png)

For negotiated changes, use **Create revision**. The latest draft can be edited until it is finalized. Previously finalized revisions retain their saved addresses, amounts and terms.

## 5. Turn an accepted offer into an order

After the customer accepts the quotation, review the status in the request and use **Create WooCommerce order** in the order handoff section. Confirm availability if requested. LibreRFQ transfers the agreed quantities, amounts, taxes and shipping into a WooCommerce order with pending payment status.

Open the linked order in WooCommerce and use **Send order details to customer** to share the payment link, or copy the order's customer payment page link. The customer can then pay through WooCommerce using the available payment methods. Customers with an assigned account can also pay in **My account → Orders**. Continue invoicing, inventory and shipping through your usual WooCommerce workflow. See [Paying for orders](https://woocommerce.com/document/managing-orders/paying-for-orders/).

For schools and other customers buying on invoice, use your normal invoicing workflow with the agreed payment term and receive payment by bank transfer. Record the payment in WooCommerce once it arrives. WooCommerce's built-in direct bank transfer is available for offline payments; a dedicated invoice-payment option at checkout requires a compatible WooCommerce payment method.

## 6. Optional automation and data exchange

- **Automatic offers:** Enable in Quote delivery once tax, shipping, availability and bilingual terms have been tested. Eligible in-stock requests can receive a PDF without staff intervention. Requests with insufficient stock or additional messages remain open for review.
- **Customer account:** Customers can view issued offers in their account when the inquiry is linked to their account and email address.
- **Reminders:** Enable expiry reminders in Quote delivery and verify that WordPress Cron runs on your hosting service.
- **Export and import:** Use JSON for full request and quotation records, or CSV for analysis in a spreadsheet. Full exports include personal data and issued documents.

Before opening a live shop, run a test request, issue an offer in each language, accept it and create a WooCommerce order using your actual tax, shipping, mail and payment settings.

For installation requirements, integration hooks, translation contributions and technical limitations, see the [README](../README.md).
