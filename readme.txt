=== BlockBee Cryptocurrency Payment Gateway for WooCommerce ===
Contributors: blockbee
Tags: crypto payments, bitcoin, usdt, usdc, stablecoin
Requires at least: 7.0
Tested up to: 7.2
Stable tag: 2.0.2
Requires PHP: 7.4
WC requires at least: 11.2
WC tested up to: 11.4.1
License: MIT

Accept Bitcoin, Ethereum, USDT, USDC, Solana and other cryptocurrency payments in WooCommerce, paid straight to your own wallet.

== Description ==

Accept payments in Bitcoin, Ethereum, Bitcoin Cash, Litecoin, Solana, BNB, USDT, SHIB, DOGE, and many more directly to your crypto wallet.

= Allow users to pay with crypto directly on your store =

The BlockBee plugin extends WooCommerce, allowing you to get paid in crypto directly on your store, with a simple setup.

= Accepted cryptocurrencies & tokens include: =

* (BTC) Bitcoin
* (ETH) Ethereum
* (BCH) Bitcoin Cash
* (LTC) Litecoin
* (TRX) Tron
* (BNB) Binance Coin
* (USDT) USDT
* (USDC) USDC
* (SHIB) Shiba Inu
* (DOGE) Dogecoin
* (SOL) Solana

among many others, for a full list of the supported cryptocurrencies and tokens, check [this page](https://blockbee.io/cryptocurrencies/).

Stablecoins include USDT on TRC20 (Tron), ERC20, BEP20, Polygon, Solana, Base and TON, and USDC on ERC20, BEP20, Polygon, Solana, Base and Arbitrum.

= Features =

* Works with both the WooCommerce block checkout and the classic checkout
* Supports WooCommerce Subscriptions
* Supports WooCommerce HPOS (High-Performance Order Storage)
* QR codes with or without the amount
* Handles partial payments and shows a payment history on the order page
* Payment tolerance for small underpayments
* Cancels unpaid orders after a time you choose
* Can add service and blockchain fees at checkout
* Light and dark color schemes
* Translated into German, Spanish, French, Italian, Portuguese, Russian, Ukrainian and Chinese

= Auto-value conversion =

BlockBee will attempt to automatically convert the value you set on your store to the cryptocurrency your customer chose.

Exchange rates are fetched every 5 minutes from CoinGecko.

Supported currencies for automatic exchange rates are:

* (USD) United States Dollar
* (EUR) Euro
* (GBP) Great Britain Pound
* (CAD) Canadian Dollar
* (JPY) Japanese Yen
* (AED) UAE Dollar
* (MYR) Malaysian Ringgit
* (IDR) Indonesian Rupiah
* (THB) Thai Baht
* (CHF) Swiss Franc
* (COP) Colombian Peso
* (SGD) Singapore Dollar
* (RUB) Russian Ruble
* (ZAR) South African Rand
* (TRY) Turkish Lira
* (LKR) Sri Lankan Rupee
* (XAF) CFA Franc
* (RON) Romanian Leu
* (BGN) Bulgarian Lev
* (HUF) Hungarian Forint
* (CZK) Czech Koruna
* (PHP) Philippine Peso
* (PLN) Poland Zloti
* (UGX) Uganda Shillings
* (MXN) Mexican Peso
* (INR) Indian Rupee
* (HKD) Hong Kong Dollar
* (CNY) Chinese Yuan
* (BRL) Brazilian Real
* (DKK) Danish Krone

If your WooCommerce's currency is none of the above, the exchange rates will default to USD.
If you're using WooCommerce in a different currency not listed here and need support, please [contact us](https://blockbee.io/contacts/) via our live chat.

**Note:** BlockBee will not exchange your crypto for FIAT or other crypto, just convert the value.

= Why choose BlockBee? =

BlockBee has no setup fees, no monthly fees, no hidden costs.
All you need to do is to register at our dashboard [click here](https://dash.blockbee.io/), set up your addresses, get an API Key, and you're ready to go.
As soon as your customers pay we forward your earnings directly to your own wallet.

BlockBee has a low 1% fee on the transactions processed. No hidden costs.
For more info on our fees [click here](https://blockbee.io/fees/).

== Installation ==

= Using The WordPress Dashboard =

1. Go to Plugins > Add New Plugin in the WordPress dashboard
2. Search for 'BlockBee Cryptocurrency Payment Gateway for WooCommerce'
3. Click 'Install Now'
4. Activate the plugin on the Plugin dashboard

= Uploading in WordPress Dashboard =

1. Go to Plugins > Add New Plugin in the WordPress dashboard
2. Click 'Upload Plugin'
3. Select `blockbee-cryptocurrency-payment-gateway.zip` from your computer
4. Click 'Install Now'
5. Activate the plugin in the Plugin dashboard

= Using FTP =

1. Download `blockbee-cryptocurrency-payment-gateway.zip`
2. Extract the `blockbee-cryptocurrency-payment-gateway` directory to your computer
3. Upload the `blockbee-cryptocurrency-payment-gateway` directory to the `/wp-content/plugins/` directory
4. Activate the plugin in the Plugin dashboard

= Updating =

Automatic updates should work like a charm; as always though, ensure you backup your site just in case.

== Configuration ==

1. Go to WooCommerce settings
2. Select the "Payments" tab
3. Activate the payment method (if inactive)
4. Set the name you wish to show your users on Checkout (for example: "Cryptocurrency")
5. Fill the payment method's description (for example: "Pay with cryptocurrency")
6. Select which cryptocurrencies you wish to accept (control/command + click to select many). Addresses are set in BlockBee dashboard.
7. Paste the API Key you got from your BlockBee dashboard.
8. Click "Save Changes"
9. All done!

== Frequently Asked Questions ==

= Do I need an API key? =

Yes. To use our service you will need to register at our [dashboard](https://dash.blockbee.io/) and create a new API Key.

= How long do payments take before they're confirmed? =

This depends on the cryptocurrency you're using. Bitcoin usually takes up to 11 minutes, Ethereum usually takes less than a minute.

= Is there a minimum for a payment? =

Yes, the minimums change according to the chosen cryptocurrency and can be checked [here](https://blockbee.io/cryptocurrencies/).
If the WooCommerce order total is below the chosen cryptocurrency's minimum, an error is raised to the user.

= Where can I find more documentation on your service? =

You can find more documentation about our service on our [website](https://blockbee.io/) and our [technical documentation](https://docs.blockbee.io/get-started/woocommerce) page.
If there's anything else you need that is not covered on those pages, please get in touch with us, we're here to help you!

= Where can I get support? =

The easiest and fastest way is via our live chat on our [website](https://blockbee.io), via our [contact form](https://blockbee.io/contacts/), via [discord](https://discord.gg/pQaJ32SGrR) or via [telegram](https://t.me/blockbee_support).

== Screenshots ==

1. Payment page with the amount and Bitcoin address
2. Choosing a cryptocurrency at checkout
3. QR codes with and without the amount on mobile
4. Partial payment and remaining balance
5. Waiting for network confirmation
6. Payment confirmed
7. QR code, color scheme and order settings

== Changelog ==

= 1.0.0 =
* Initial release.

= 1.0.1 =
* Minor fixes.

= 1.0.2 =
* Minor fixes.

= 1.0.3 =
* Minor fixes.
* UI improvements.

= 1.0.4 =
* Minor fixes.

= 1.0.5 =
* Minor fixes.

= 1.0.6 =
* Minor fixes.

= 1.0.7 =
* Minor fixes.
* Improvements on the callback processing algorithm

= 1.0.8 =
* Minor fixes.

= 1.0.9 =
* Minor fixes.

= 1.0.10 =
* Minor fixes.

= 1.0.11 =
* Minor fixes.

= 1.0.12 =
* Minor fixes.

= 1.0.13 =
* Minor fixes.

= 1.0.14 =
* Performance improvements.
* Minor fixes.

= 1.0.15 =
* Minor fixes.

= 1.0.16 =
* Minor fixes.

= 1.0.17 =
* Support for WooCommerce HPOS.
* Minor fixes.

= 1.0.18 =
* Add new choices for order cancellation.

= 1.0.19 =
* Minor fixes and improvements.

= 1.0.20 =
* Minor fixes and improvements.

= 1.1.0 =
* Support for new languages: German, French, Ukrainian, Russian and Chinese.

= 1.1.1 =
* Minor fixes and improvements.

= 1.1.2 =
* Minor fixes and improvements.

= 1.1.3 =
* Minor fixes and improvements.

= 1.1.4 =
* Minor fixes and improvements.

= 1.1.5 =
* Minor fixes and improvements.

= 1.1.6 =
* Minor improvements

= 1.1.7 =
* Minor improvements

= 1.2.0 =
* Support BlockBee Checkout page
* Minor improvements

= 1.2.1 =
* Minor fixes.

= 1.2.2 =
* Minor fixes.

= 1.2.3 =
* Minor fixes.

= 1.2.4 =
* Minor fixes.

= 1.2.5 =
* Minor fixes.

= 1.2.6 =
* Minor improvements.

= 1.2.7 =
* Minor improvements.
* Minor fixes.

= 1.2.8 =
* Minor improvements.
* Minor fixes.

= 1.3.0 =
* Version bump.

= 1.4.0 =
* Now supports WordPress Blocks.
* Bug fixes.

= 1.4.1 =
* Bug fixes.

= 1.4.2 =
* Bug fixes.

= 1.4.3 =
* Bug fixes.

= 1.5.0 =
* Callback improvements
* Minor bugfixes

= 1.5.2 =
* Minor bugfixes

= 1.5.3 =
* New customization options
* Minor bugfixes

= 1.5.4 =
* Minor bugfixes

= 1.5.5 =
* Minor bugfixes

= 1.5.6 =
* Minor bugfixes

= 1.5.7 =
* Minor bugfixes
* Add a refresh coins option

= 1.5.8 =
* Minor bugfixes

= 1.5.9 =
* Added payment tolerance option to handle minor payment discrepancies
* Minor bugfixes

= 1.5.10 =
* Show minimum transaction amount on the payment page
* Translation fixes
* Minor bugfixes

= 1.5.11 =
* Minor UI fixes

= 1.6.0 =
* Bugfixes and security hardening

= 1.6.1 =
* Version bump

= 1.6.2 =
* New plugin name
* Translation updates

= 1.6.3 =
* Bugfixes

= 1.6.4 =
* Bugfixes

= 2.0.0 =
* Redesigned payment page
* Payment details now appear before the order details
* QR codes now appear automatically
* Improved the cryptocurrency selector at checkout
* Improved payment status and transaction history updates
* Improved stylesheet loading on the payment page
* Removed the plugin’s dependency on jQuery
* Translation updates
* Minor bugfixes

= 2.0.1 =
* Option to show only the address QR code on the Checkout page
* Clearer QR code setting labels
* Translation updates

= 2.0.2 =
* New installs now cancel unpaid orders after 1 hour by default. Your saved setting does not change
* Partly paid orders now wait for your review when the time to pay runs out
* Payments that are too large, or arrive late, twice or to an old address, are now noted on the order
* Payments that arrive within 5 minutes of a price update are now accepted at the previous price
* If you change the total of an unpaid order, the amount to pay now changes with it
* Checkout orders whose total was raised before the payment now wait for your review
* Checkout orders now get an extra hour to confirm before they are cancelled
* Fixed orders that stayed unpaid after a second payment attempt or a price update
* Unpaid orders are now cancelled on time instead of up to an hour late
* Fixed "Check for Callbacks" not finding payments
* Fixed the service fee that was sometimes missing with Checkout
* Fixed the payment page of open orders after Checkout is switched on or off
* The payment details of an order are now read-only on the order page
* Paid orders that you put on hold now stay on hold until you change them
* Fixed payments that could be lost when the shop updated an order page opened before the payment
* Fixed paid orders being cancelled after the shop put them on hold
* The first quote now always uses the order's currency
* The block checkout now accepts orders worth exactly the minimum
* Closed orders no longer show the payment details
* Translation updates
* Minor bugfixes

== Upgrade Notice ==

= 2.0.2 =
New installs now cancel unpaid orders after 1 hour by default; your saved setting does not change. Partly paid orders now wait for your review when the time to pay runs out.

= 2.0.0 =
Redesigned payment page. The “QR Code by default” setting was removed. Available QR codes now appear automatically while payment is due.
