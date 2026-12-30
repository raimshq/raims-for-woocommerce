=== Raims for WooCommerce ===
Contributors: raims
Tags: woocommerce, pix, boleto, payments, brazil
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.4.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept Pix and boleto at checkout and confirm payments on your WooCommerce orders.

== Description ==

Raims for WooCommerce lets stores that charge in Brazilian reais (BRL) offer Pix and boleto at checkout. The plugin supports classic checkout and Checkout Blocks. After placing the order, customers see a Pix QR code and a copy-and-paste code, or the boleto payment code and due date.

Choose which payment methods to offer, set the boleto due period, and connect your Raims account in WooCommerce. The plugin checks signed webhooks and verifies payment through the Raims API before marking an order as paid. It also lets merchants request eligible Pix refunds from an order.

Customers pay in the store by default. Under **Payment methods**, select **On the Raims checkout** to send them directly to Raims for Pix or boleto payment after they place the order, including when issuance is pending.

The plugin includes Brazilian Portuguese and US English. The settings page follows the WordPress user's language, and checkout follows the store language. Text entered by the merchant is displayed as saved.

== Installation ==

1. Use WooCommerce 9.9 or later and set the store currency to BRL. Enable the PHP Sodium extension to save API credentials in the settings.
2. Install and activate Raims for WooCommerce from the WordPress Plugins screen. If you have the ZIP, choose **Plugins > Add New Plugin > Upload Plugin**.
3. In **WooCommerce > Settings > Payments**, open **Pix Raims** or **Boleto Raims**. In **Account and webhooks**, select Sandbox or Production and save an API key for that environment.
4. Select **Test connection**. Use **Configure webhook** to set up delivery to your store's public HTTPS URL, or register the URL in Raims and save the webhook secret in WooCommerce. Send a test webhook to confirm delivery.
5. In **Payment methods**, enable Pix, boleto, or both. Set the due period if you offer boleto, then save the settings.

If you installed an earlier ZIP under the `raims-woocommerce` folder, deactivate that copy before activating this one. The WooCommerce payment settings and existing orders carry over.

== Frequently Asked Questions ==

= Do I need a Raims account? =

Yes. Connect a Raims business account with access to Pix or boleto and create an API key with the permissions needed for the features you use. Use Sandbox to test the setup before accepting payments in Production. [Raims](https://raims.com/en/) · [API documentation](https://docs.raims.com/)

= What does the customer need at checkout? =

Both payment methods require a CPF or CNPJ. Boleto also requires the customer's name, email address, and a complete Brazilian billing address, including the street number.

= Where can I get help? =

For help with the API key, checkout setup, or webhooks, contact Raims integration support. [Raims support](https://raims.com/en/help)

== External services ==

The plugin connects to the Raims API at `https://api.raims.com` in Sandbox and Production. It uses the API to test the connection, find or register customers, issue charges, retrieve payment instructions, verify payments, manage webhooks, and request or check eligible Pix refunds.

* **Customer lookup and billing.** The plugin sends the customer's CPF or CNPJ to look up or create a record in Raims. For boleto, it sends the billing name, email address, and Brazilian billing address when creating the customer or filling in missing billing details.
* **Payments and refunds.** The plugin sends the Raims customer or charge ID and the information needed for the operation. This includes the payment method, order reference, amount and due date for a charge, and the amount and optional reason for a Pix refund.
* **Hosted checkout.** When enabled, the plugin requests a hosted payment link and sends the order confirmation URL when it meets the API's HTTPS requirements.
* **Webhooks.** Automatic setup sends the store's webhook URL and the required event types to Raims. Raims sends signed payment and refund updates to that URL so WooCommerce can reconcile orders.

[Raims Platform Terms of Use](https://raims.com/en/terms) · [Raims Privacy Policy](https://raims.com/en/privacy)

== Changelog ==

= 0.4.0 =
* Check the monthly boleto quota and explain when boleto is temporarily unavailable. When an issuance is refused for lack of quota, customers can choose another available payment method.
* Open the Raims checkout even when Pix or boleto issuance is pending, if the store selected hosted payment.

= 0.3.0 =
* Let stores offer the Raims hosted checkout for Pix and boleto. Customers can resume the same payment from the order page.

= 0.2.27 =
* Show payment codes inside the card and keep the QR code and copy button in place when the code is expanded.

= 0.2.26 =
* Keep the copy button the same size and open the payment code without shifting the order page.

= 0.2.25 =
* Show "Copied" on the Pix and boleto copy buttons and briefly disable them after a successful copy.

= 0.2.24 =
* Add a chevron to show when the Pix code or boleto payment line is expanded.

= 0.2.23 =
* Use the Raims brand orange for the payment button in Raims style.

= 0.2.22 =

* The Pix and boleto cards match the store theme by default. The Raims style is available in Payment appearance.
* The payment due date follows the store's format and time zone when the order page refreshes the payment status.

= 0.2.21 =

* Used an explicitly separated house number from the street field and accepted the registered neighborhood at the end of the boleto address complement.

= 0.2.20 =

* Fixed boleto checkouts where the street field repeated the house number or the customer left the optional address complement blank.

= 0.2.19 =

* Made payment instructions easier to find on the order confirmation page, with a prominent amount, due date, and copy button for Pix and boleto.

= 0.2.18 =

* At classic checkout, the Raims payment methods reuse the CPF or CNPJ field from Brazilian Market when available. The Raims form marks the document as required when it provides the field.
* The directory package uses the `raims-for-woocommerce` slug and preserves existing payment settings and order records.

= 0.2.17 =

* Improved the layout of Pix and boleto payment instructions on order pages, including narrow layouts and dark themes.

= 0.2.16 =

* Added English installation instructions and a description of the data the plugin sends to Raims.

= 0.2.15 =

* Added US English translations for the settings, checkout, and payment instructions alongside Brazilian Portuguese.
