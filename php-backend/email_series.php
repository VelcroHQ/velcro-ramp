<?php

declare(strict_types=1);

/**
 * Automatic emails: a series about Velcro's features, sent to the marketing list three times a week
 * (Monday, Wednesday and Friday at 10:00 Lagos time unless the admin changes it).
 *
 * Each send is an ordinary campaign (email_campaigns), so it goes out in batches with the cron, carries the
 * unsubscribe link, and shows in the admin's campaign history. Emails about a feature that is switched off
 * (swaps, dedicated addresses, payment links, other countries) are skipped until it's on. After the last
 * email the series starts again from the first.
 *
 * Off until the admin turns it on (settings: email_series.enabled).
 */

// Body: paragraphs separated by a blank line. {referral_fee} is filled in when it's sent.
const EMAIL_SERIES = [
    [
        'key' => 'how-it-works',
        'subject' => 'Crypto to your bank in three steps',
        'preheader' => 'Pick the coin, add your bank, send. That is all.',
        'title' => 'Crypto to your bank in three steps',
        'body' => "Turning USDT, USDC, BTC, ETH or SOL into money in your bank account takes three steps on Velcro.\n\n1. Choose the coin and the network you are sending from.\n2. Pick your bank and enter your account number. We show the account name so you know it's right.\n3. Send to the deposit address we give you.\n\nIn Nigeria the money is usually in your account within about 30 seconds of your crypto arriving. No sign-up, no app to download.",
        'cta_label' => 'See today\'s rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'buy-with-transfer',
        'subject' => 'Buying crypto? A bank transfer is all it takes',
        'preheader' => 'Pay from your bank app and the coins go straight to your wallet.',
        'title' => 'Buy crypto with a simple bank transfer',
        'body' => "Velcro works both ways. Open the Bank to crypto tab, choose what you want (USDT, USDC, BTC, ETH or SOL) and paste your wallet address.\n\nWe give you an account to pay into from any bank app. Once your transfer lands, the coins are sent to your wallet and you get a receipt by email.\n\nNo cards, no peer-to-peer haggling, no waiting for someone to release your coins.",
        'cta_label' => 'Open Bank to crypto',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'networks',
        'subject' => 'TRON, BNB Chain or Solana: which should you send on?',
        'preheader' => 'The same USDT can travel on different networks. Here is how to choose.',
        'title' => 'Picking the right network',
        'body' => "USDT and USDC live on several blockchains, called networks. The coin is the same; the road it travels on is different.\n\nNetwork fees are charged by the blockchain, not by Velcro. Solana and BNB Chain are usually the cheapest to send on. TRON and Ethereum can cost more, so check your wallet's fee before you send.\n\nThe one rule that matters: send on the network you picked in Velcro. The deposit address only works on that network.",
        'cta_label' => 'Start an order',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'saved-accounts',
        'subject' => 'Paying the same account again? One tap.',
        'preheader' => 'Velcro remembers the accounts you have been paid to.',
        'title' => 'Your bank account, one tap away',
        'body' => "After your first order, Velcro saves the bank account you were paid to on your phone.\n\nNext time, it shows at the top of the form, like \"OPay ••6789\". Tap it and your bank and account number are filled in, and the name is checked again for you.\n\nVerified your email for order history? Accounts from your past orders show up on any device too. You can remove one any time with the × beside it.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'safety-seed',
        'subject' => 'We will never ask for your seed phrase',
        'preheader' => 'A few simple rules that keep your crypto safe.',
        'title' => 'Staying safe with crypto',
        'body' => "Velcro will never ask for your seed phrase, private key or wallet password. Anyone who does is trying to steal from you.\n\nOnly use Velcro at ramp.usevelcro.com. We don't send payment details by WhatsApp or DM, and we never ask you to \"verify\" your wallet.\n\nIf someone says they work for Velcro and asks you to pay them, stop and write to support@usevelcro.com first.",
        'cta_label' => 'Visit the official site',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'see-before-you-send',
        'subject' => 'Know exactly what you will get, before you send',
        'preheader' => 'The rate and the fee are on the screen before you commit.',
        'title' => 'No surprises at the end',
        'body' => "On Velcro you see the rate and the amount you will receive before you send anything. The fee is shown on screen too, so the number you see is the number you get.\n\nOnce your order is done you get a receipt by email with the amount, the account it went to, and a reference you can quote if you ever need help.\n\nWant to check the rate right now? It updates live on the homepage.",
        'cta_label' => 'Check the live rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'private-history',
        'subject' => 'Your order history, kept private',
        'preheader' => 'Only you can open it, with a code sent to your email.',
        'title' => 'Every order, in one place',
        'body' => "Open the menu on Velcro and tap History to see every order you have made: amounts, rates, status and receipts.\n\nTo keep it private, we send a short code to your email the first time you open it on a device. Nobody who just knows your email can see your orders.\n\nHandy for keeping records, or for checking an order while you wait for it to land.",
        'cta_label' => 'See my history',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'referrals',
        'subject' => 'Share Velcro and earn on every order',
        'preheader' => 'Get {referral_fee}% of every successful order your friends make.',
        'title' => 'Refer friends, earn USDC',
        'body' => "Know someone who changes crypto to naira? Share your Velcro link with them.\n\nYou earn {referral_fee}% of every successful order they make through your link, paid out to you in USDC. No limit on how many friends you invite.\n\nYou'll find your link under Rewards in the Velcro menu.",
        'cta_label' => 'Get my link',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'countries',
        'subject' => 'Velcro works beyond Nigeria',
        'preheader' => 'Get paid to mobile money and banks across Africa.',
        'title' => 'Paying family or friends in another country?',
        'body' => "Velcro pays out in many African countries, not just Nigeria: to mobile money in places like Ghana and Kenya, and to bank accounts where that's how people get paid.\n\nPick the country at the top of the form and Velcro shows its currency, its rate and how quickly money usually arrives there.\n\nIt's a simple way to send crypto home as local money.",
        'cta_label' => 'See the countries',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'countries',
    ],
    [
        'key' => 'merchant',
        'subject' => 'Run a business? Take crypto, get paid in naira',
        'preheader' => 'Velcro Merchant gives you your own branded payment page.',
        'title' => 'Your own crypto checkout, in your brand',
        'body' => "With Velcro Merchant, your business gets its own payment page with your name, logo and colours.\n\nCustomers pay in crypto. You are paid in naira to your bank account, and you can add your own markup on each order.\n\nYou can follow every customer order from your merchant dashboard.",
        'cta_label' => 'Apply for Velcro Merchant',
        'cta_url' => 'https://merchant.usevelcro.com/',
    ],
    [
        'key' => 'install-app',
        'subject' => 'Put Velcro on your home screen',
        'preheader' => 'Open it like an app, without the app store.',
        'title' => 'Velcro, one tap away',
        'body' => "You can add Velcro to your phone's home screen. It opens full screen, just like an app, and there's nothing to download from the app store.\n\nOpen ramp.usevelcro.com, tap the menu, then Install app. On iPhone, tap Share and then Add to Home Screen.\n\nNext time you need to cash out or top up, it's right there.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'track-order',
        'subject' => 'Watch your order, step by step',
        'preheader' => 'From deposit seen to money in your bank, live.',
        'title' => 'Always know where your money is',
        'body' => "After you send, Velcro shows each step as it happens: deposit seen, deposit confirmed, sending, and paid.\n\nYou can close the page; we email you when it's done. And if anything takes longer than usual, the order page tells you why instead of leaving you guessing.\n\nNeed a person? Our support team is a WhatsApp message away, right from the Velcro site.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'three-checks',
        'subject' => 'Three quick checks before you hit send',
        'preheader' => 'Ten seconds that save a lot of stress.',
        'title' => 'Three checks before you send',
        'body' => "1. The coin: sending USDT? Make sure it's USDT, not another token, leaving your wallet.\n\n2. The network: it must match the one you chose on Velcro, such as TRON or BNB Chain.\n\n3. The address: copy it with the copy button or scan the QR code. Never type it by hand.\n\nThat's it. Get those three right and your money lands where it should.",
        'cta_label' => 'Start an order',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'late-deposits',
        'subject' => 'Sent a little late? We still catch it.',
        'preheader' => 'Velcro watches your deposit address so your money isn\'t left behind.',
        'title' => 'We look out for late deposits',
        'body' => "Each Velcro order has a time window to send your crypto. Life happens, and sometimes a transfer lands after it closes.\n\nVelcro keeps watching your deposit address for a day. If your USDT or USDC arrives late, we spot it and ask for the order to be paid out automatically, so you don't have to message anyone.\n\nIf something still needs a hand, our team sees it and reaches out to you.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'stablecoins',
        'subject' => 'Why so many people hold USDT and USDC',
        'preheader' => 'Digital dollars you can turn into naira whenever you need.',
        'title' => 'Stablecoins, explained simply',
        'body' => "USDT and USDC are stablecoins: digital money designed to stay worth about one US dollar each.\n\nPeople use them to get paid from abroad, to hold dollars, or to move money quickly between wallets and countries.\n\nWhen you need local money, Velcro turns them into naira in your bank account, usually within about 30 seconds in Nigeria.",
        'cta_label' => 'See the rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'small-buys',
        'subject' => 'Small, regular buys add up',
        'preheader' => 'You don\'t need a big amount to get started.',
        'title' => 'Start small',
        'body' => "Many people buy a little crypto at a time, say every week or every payday, instead of one big purchase.\n\nOn Velcro you can buy with a simple bank transfer, so small amounts are just as easy as big ones. The coins go straight to your own wallet.\n\nThis isn't financial advice: only use money you're comfortable holding in crypto.",
        'cta_label' => 'Open Bank to crypto',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'speed',
        'subject' => 'From your wallet to your bank in about 30 seconds',
        'preheader' => 'What happens behind the scenes when you cash out.',
        'title' => 'What happens in those 30 seconds',
        'body' => "The moment your crypto arrives at your Velcro deposit address, we see it on the blockchain.\n\nWe confirm it, convert it to naira, and send it to the account you picked by instant bank transfer.\n\nIn Nigeria that usually takes about 30 seconds from start to finish, and you get an email receipt the moment it's paid.",
        'cta_label' => 'Try it',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'dedicated-address',
        'subject' => 'One address that always pays your bank',
        'preheader' => 'Send any time, without starting an order first.',
        'title' => 'Your own permanent deposit address',
        'body' => "With a dedicated address, you get one USDT or USDC address that is linked to your bank account for good.\n\nSend to it whenever you like, from any wallet or exchange. Each deposit is paid to your bank automatically, with no order to start first.\n\nIt's ideal if you get paid in crypto regularly. Find it in the Velcro menu.",
        'cta_label' => 'Get my address',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'dedicated',
    ],
    [
        'key' => 'payment-links',
        'subject' => 'Get paid in crypto with a link',
        'preheader' => 'Share a link. They pay in crypto. You get naira.',
        'title' => 'A payment link of your own',
        'body' => "Freelancer, seller or creator? Create a Velcro payment link and share it with whoever needs to pay you.\n\nThey pay in crypto through your link, and the money lands in your bank account as naira.\n\nYou can make one from the Velcro menu in a minute.",
        'cta_label' => 'Create a link',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'paylinks',
    ],
    [
        'key' => 'swaps',
        'subject' => 'Swap one stablecoin for another',
        'preheader' => 'USDT on TRON to USDC on Base, and more.',
        'title' => 'Swaps are here',
        'body' => "Need USDC on Base but holding USDT on TRON? Use the Swap tab on Velcro.\n\nPick what you send and what you want, paste the wallet to receive it, and send to the deposit address. Your new coins are sent to your wallet automatically.\n\nYou see what you'll get before you send, just like every other Velcro order.",
        'cta_label' => 'Open Swap',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'swap',
    ],
    [
        'key' => 'support',
        'subject' => 'Real people, quick answers',
        'preheader' => 'Our team is a WhatsApp message away.',
        'title' => 'Here when you need us',
        'body' => "Questions about an order, a rate or a feature? Message our support team on WhatsApp from the Velcro site, or write to support@usevelcro.com.\n\nHave your order reference ready (it's on your receipt) and we can look it up straight away.\n\nAnd remember: real Velcro support will never ask for your seed phrase or for you to send crypto to \"fix\" anything.",
        'cta_label' => 'Visit Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/contact',
    ],
    [
        'key' => 'no-signup',
        'subject' => 'Do I need an account to use Velcro?',
        'preheader' => 'No. Your email is enough.',
        'title' => 'No account needed',
        'body' => "You don't need to sign up, set a password or upload documents to use Velcro for everyday orders.\n\nWe ask for your email so we can send your receipt and order updates, and so only you can open your order history.\n\nThat's why your first order can be done in about a minute.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'any-time',
        'subject' => 'Weekend? Late night? Velcro is open.',
        'preheader' => 'Place an order any time of day.',
        'title' => 'Open when you need it',
        'body' => "You can place a Velcro order any time of day, weekends included. There are no opening hours to wait for and nobody you need to wait on to release funds.\n\nSo when crypto lands in your wallet on a Saturday night, you can have naira in your account before you put your phone down.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'receipts',
        'subject' => 'Every order comes with a receipt',
        'preheader' => 'Keep a clean record of what you sent and received.',
        'title' => 'Clean records, automatically',
        'body' => "Each time an order is paid, Velcro emails you a receipt: what you sent, what you received, the rate, and the account it went to.\n\nIt also has a reference number. Quote it if you ever need help, and we can find your order straight away.\n\nThey're useful for your own records, for your business, or for tax time.",
        'cta_label' => 'See my history',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => "usdt-vs-usdc",
        'subject' => "USDT or USDC? Here's the difference",
        'preheader' => "Two digital dollars, two different companies.",
        'title' => "USDT and USDC, side by side",
        'body' => "USDT and USDC are both stablecoins: digital money designed to stay worth about one US dollar.\n\nThe main difference is who issues them. USDT comes from a company called Tether, and USDC from a company called Circle. Both are widely used, and both move on several networks.\n\nVelcro takes both. Whichever one you hold, you can turn it into naira in your bank account the same way.",
        'cta_label' => "See today's rate",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "network-fees",
        'subject' => "Why does my wallet charge a fee to send?",
        'preheader' => "It's the blockchain's fee, and it's not Velcro's.",
        'title' => "Network fees, explained",
        'body' => "Every time you send crypto, the blockchain charges a small fee to process it. It goes to the network, not to Velcro, and your wallet shows it before you confirm.\n\nThe fee depends on the network. Solana and BNB Chain are usually the cheapest. Ethereum can cost much more when it's busy.\n\nVelcro's own fee is separate and shown on screen before you send, so you always know what you'll receive.",
        'cta_label' => "Compare networks",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "from-exchange",
        'subject' => "Cashing out from an exchange? Send straight to Velcro",
        'preheader' => "Withdraw to your Velcro deposit address and skip the middle step.",
        'title' => "From exchange to bank, directly",
        'body' => "Holding USDT or USDC on an exchange? You don't need to move it to another wallet first.\n\nStart an order on Velcro, copy the deposit address, then use your exchange's Withdraw button to send to it. Pick the same network you chose on Velcro.\n\nOnce the exchange sends it out, we take it from there and pay your bank.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "clipboard-check",
        'subject' => "Check the first and last characters",
        'preheader' => "A two-second habit that protects every transfer.",
        'title' => "Paste, then check",
        'body' => "Some phone malware quietly swaps a crypto address you've copied for a scammer's address.\n\nThe fix takes two seconds: after you paste your Velcro deposit address into your wallet, check that the first four and last four characters match what Velcro shows.\n\nIf they don't match, stop, and scan the QR code instead.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "bitcoin-time",
        'subject' => "Selling Bitcoin? Here's why it takes a little longer",
        'preheader' => "Bitcoin needs the network to confirm your transfer first.",
        'title' => "Why Bitcoin takes a bit longer",
        'body' => "Stablecoins on fast networks usually arrive in seconds. Bitcoin is different: the network groups transfers into blocks about every ten minutes, and we wait for your transfer to be confirmed before paying out.\n\nThat usually takes 10 to 60 minutes, depending on how busy the network is and the fee your wallet paid.\n\nYou can close the page while you wait. We email you as soon as it's paid.",
        'cta_label' => "Sell Bitcoin",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "amount-sent",
        'subject' => "Sent a bit more or less? Here's what happens",
        'preheader' => "We pay out based on what actually arrives.",
        'title' => "What if the amount is different?",
        'body' => "Wallets and exchanges sometimes take their fee out of the amount you send, so a little less arrives than you typed. That's fine.\n\nVelcro pays out based on what actually arrives at your deposit address, as long as it's above the minimum for that coin.\n\nYour receipt shows the exact amount we received and what we paid you.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "minimums",
        'subject' => "Check the minimum before you send",
        'preheader' => "It's right under the amount box.",
        'title' => "Mind the minimum",
        'body' => "Each coin and country has a minimum order, and Velcro shows it under the amount box before you start.\n\nOn some networks, like TRON and Ethereum, the minimum is a little higher because sending costs more there.\n\nIf you ever send less than the minimum by mistake, message our support team with your order reference and we'll help.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "fake-agents",
        'subject' => "The \"Velcro agent\" who isn't",
        'preheader' => "We never ask you to pay a person.",
        'title' => "Watch out for fake agents",
        'body' => "Scammers sometimes pretend to be Velcro staff on WhatsApp, Telegram or Instagram and ask people to send crypto or money to them \"to complete\" an order.\n\nVelcro never asks you to pay a person. Every order happens on ramp.usevelcro.com, and payment details only ever show inside your order.\n\nIf someone claims to work for Velcro and asks you to pay them, stop and write to support@usevelcro.com.",
        'cta_label' => "Visit the official site",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "share-link",
        'subject' => "Five easy places to share your Velcro link",
        'preheader' => "Small posts, steady referral earnings.",
        'title' => "Where to share your link",
        'body' => "Your Velcro referral link earns you a share of every successful order your friends make. A few easy places to share it:\n\nYour WhatsApp status. The group chats where people ask how to cash out. Your social bio. Under your posts about crypto. And with the friend who always asks you to help them sell USDT.\n\nFind your link under Rewards in the Velcro menu.",
        'cta_label' => "Get my link",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "merchant-markup",
        'subject' => "Earn on every order your customers make",
        'preheader' => "Velcro Merchant lets you add your own markup.",
        'title' => "Your store, your margin",
        'body' => "With Velcro Merchant, your business gets its own branded crypto payment page.\n\nYou choose your markup on each order, so every customer payment earns you something on top. Velcro handles the crypto and pays you in naira.\n\nYou can see every customer order and your earnings from your merchant dashboard.",
        'cta_label' => "Apply for Velcro Merchant",
        'cta_url' => "https://merchant.usevelcro.com/",
    ],
    [
        'key' => "merchant-brand",
        'subject' => "Your store, your colours",
        'preheader' => "A crypto checkout that looks like your business.",
        'title' => "Make it yours",
        'body' => "Your Velcro Merchant store shows your business name, logo and colours, so customers feel at home when they pay.\n\nShare the link with your customers. They pay in crypto from any wallet, and you're paid in naira to your bank.\n\nIt works on any phone, with nothing for your customers to download.",
        'cta_label' => "Apply for Velcro Merchant",
        'cta_url' => "https://merchant.usevelcro.com/",
    ],
    [
        'key' => "mobile-money",
        'subject' => "Mobile money? Velcro pays that too",
        'preheader' => "Crypto to mobile money across Africa.",
        'title' => "Straight to mobile money",
        'body' => "In countries where people get paid by mobile money, like Ghana and Kenya, Velcro can pay your crypto out straight to a mobile money number.\n\nPick the country at the top of the form, choose the network, and enter the number. We check the name on the account before you send.\n\nIt's a quick way to get money to family in another country.",
        'cta_label' => "See the countries",
        'cta_url' => "https://ramp.usevelcro.com/",
        'requires' => "countries",
    ],
    [
        'key' => "wallet-types",
        'subject' => "Exchange wallet or your own wallet?",
        'preheader' => "Two kinds of wallet, explained in plain words.",
        'title' => "Which kind of wallet do you use?",
        'body' => "An exchange wallet is held by the exchange. It's convenient, but they hold the keys and can pause withdrawals.\n\nYour own wallet, a self-custody app on your phone, is held by you. Nobody can freeze it, but you must keep your seed phrase safe.\n\nVelcro works with both: you can send from either to cash out, and when you buy, we send to any address you give us.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "buy-network",
        'subject' => "Buying crypto? Match your wallet's network",
        'preheader' => "Paste an address from the same network you choose.",
        'title' => "Right coin, right network",
        'body' => "When you buy on Velcro, you choose a coin and a network, like USDT on TRON, then paste your wallet address.\n\nMake sure the address in your wallet is for that same network. A TRON address starts with T, and addresses on BNB Chain and Ethereum start with 0x.\n\nGet the match right and your coins arrive exactly where you expect.",
        'cta_label' => "Open Bank to crypto",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "freelancers",
        'subject' => "Freelancer? Get paid in USDT, spend in naira",
        'preheader' => "A simple route from your client abroad to your bank.",
        'title' => "For freelancers and remote workers",
        'body' => "More clients abroad now pay in USDT or USDC. It's fast for them, and it's fast for you too.\n\nAsk your client to send stablecoins to your wallet. When you need naira, cash out on Velcro and it's in your bank account, usually in about 30 seconds.\n\nEvery order comes with a receipt, which makes it easy to keep track of your income.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "family-abroad",
        'subject' => "Family abroad? They can send you USDT",
        'preheader' => "A quick way to receive money from overseas.",
        'title' => "Money from family, made simple",
        'body' => "If family abroad sends you money, they can send USDT or USDC to your wallet instead of waiting on a slow transfer.\n\nWhen it lands, cash it out on Velcro straight to your bank account, usually within a minute.\n\nShare this email with them if it helps.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "seed-backup",
        'subject' => "Back up your wallet the right way",
        'preheader' => "Paper beats screenshots.",
        'title' => "Keep your seed phrase safe",
        'body' => "Your wallet's seed phrase, the 12 or 24 words, is the master key to your crypto. Whoever has it controls the wallet.\n\nWrite it on paper and keep it somewhere safe. Don't screenshot it, email it, or save it in your notes app, where it can be stolen.\n\nAnd never share it with anyone, including anyone who says they're from Velcro.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "bookmark",
        'subject' => "Bookmark the real Velcro",
        'preheader' => "One tap to the right site, every time.",
        'title' => "Save the real address",
        'body' => "Fake sites sometimes copy well-known apps to steal money. The simplest protection is to always open Velcro from a bookmark.\n\nOur address is ramp.usevelcro.com. Save it to your browser or add Velcro to your home screen from the menu.\n\nIf a link in a message takes you somewhere that looks like Velcro but has a different address, close it.",
        'cta_label' => "Open ramp.usevelcro.com",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "status-words",
        'subject' => "\"Delayed\", \"On hold\", \"Returned\": what they mean",
        'preheader' => "Plain words for the rare order that needs more time.",
        'title' => "What your order status means",
        'body' => "Most orders go straight through. Now and then one takes a different path, and Velcro tells you in plain words.\n\nDelayed means your payout is queued and will arrive shortly, with nothing for you to do. On hold means a routine security check, and we'll email you. Returned means your bank sent the payout back, so chat with support and we'll pay it again or refund you.\n\nYou'll see these on the order page and in your history.",
        'cta_label' => "See my history",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "one-message-help",
        'subject' => "Get help in one message",
        'preheader' => "Send your reference and we can find your order straight away.",
        'title' => "Faster help, every time",
        'body' => "When you contact Velcro support, include your order reference. It's on your receipt and on the order page.\n\nAdd what you sent (the coin and amount) and, if you have it, the transaction hash from your wallet.\n\nWith those three things we can usually sort things out in one reply.",
        'cta_label' => "Contact support",
        'cta_url' => "https://ramp.usevelcro.com/contact",
    ],
    [
        'key' => "rate-moves",
        'subject' => "Why the rate moves during the day",
        'preheader' => "Crypto prices change all the time. Here's how Velcro handles it.",
        'title' => "Rates that move with the market",
        'body' => "Crypto prices change throughout the day, so the rate on Velcro updates live too.\n\nThe amount you see before you send is an estimate based on the current rate. Your receipt shows the final amount, worked out when your crypto arrives.\n\nStablecoins like USDT and USDC move very little, which is one reason so many people use them.",
        'cta_label' => "Check the live rate",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "dark-mode",
        'subject' => "Velcro looks good in the dark too",
        'preheader' => "Turn on dark mode from the menu.",
        'title' => "Dark mode, one tap away",
        'body' => "Using Velcro late at night? Open the menu and turn on dark mode. It's easier on your eyes, and Velcro remembers your choice on that device.\n\nEvery page works the same in dark mode, from the rate to your receipts.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "five-coins",
        'subject' => "Five coins, one simple flow",
        'preheader' => "USDT, USDC, BTC, ETH and SOL.",
        'title' => "One way to cash out five coins",
        'body' => "Velcro works with the coins most people hold: USDT, USDC, Bitcoin, Ethereum and Solana.\n\nWhichever you have, the steps are the same. Pick the coin and network, add your bank, and send to your deposit address.\n\nAnd it works the other way too: you can buy any of them with a bank transfer.",
        'cta_label' => "See today's rates",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "buy-bitcoin",
        'subject' => "Buying Bitcoin with naira",
        'preheader' => "Pay by bank transfer, receive BTC in your wallet.",
        'title' => "Bitcoin, the simple way",
        'body' => "Want some Bitcoin? Open the Bank to crypto tab, choose BTC and paste your Bitcoin wallet address.\n\nWe give you an account to pay into from any bank app. Once your transfer lands, we send the Bitcoin to your wallet and email you the details.\n\nOnly buy what you're comfortable holding: Bitcoin's price can move a lot. This isn't financial advice.",
        'cta_label' => "Open Bank to crypto",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "data-promise",
        'subject' => "Only what we need to pay you",
        'preheader' => "Your email for receipts, your account for payouts.",
        'title' => "We keep it simple",
        'body' => "For everyday orders, Velcro asks for two things: an email address for your receipts, and the bank account or mobile money number you want to be paid to.\n\nWe never ask for your wallet's seed phrase or private key, and you don't need to create an account.\n\nIf anything ever asks you for more in Velcro's name, it isn't us.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "faster-tips",
        'subject' => "Three ways to get paid even faster",
        'preheader' => "Small choices that cut the wait.",
        'title' => "Faster payouts",
        'body' => "1. Send stablecoins on a fast network. USDT or USDC on Solana, BNB Chain or TRON usually lands in seconds.\n\n2. Use your saved account. One tap fills in your bank details, and the name is checked for you.\n\n3. Send to the address straight away. Your order's address is ready the moment you open it, so the sooner you send, the sooner you're paid.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "common-mistakes",
        'subject' => "Five cash-out mistakes, and how to avoid them",
        'preheader' => "Quick checks that save time and money.",
        'title' => "Avoid these five mistakes",
        'body' => "1. Sending on the wrong network. Always match the network you chose on Velcro.\n\n2. Sending a different coin. USDT is not USDC, and neither is SOL.\n\n3. Typing the address by hand. Copy it or scan the QR code.\n\n4. Sending below the minimum. It's shown under the amount box.\n\n5. Reusing an old deposit address. Each order gets its own, so start a new order each time.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "exchange-pending",
        'subject' => "Exchange says \"pending\"? Here's why",
        'preheader' => "The wait usually happens before your crypto leaves the exchange.",
        'title' => "When the exchange is the slow part",
        'body' => "Exchanges often hold withdrawals for a few minutes, sometimes longer, for their own checks before sending them out.\n\nVelcro can only see your deposit once it's actually on the blockchain. While your exchange still shows \"pending\", it hasn't left yet.\n\nAs soon as the exchange sends it, we pick it up and pay your bank. And if it arrives after your order's window, we still catch it.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "tx-hash",
        'subject' => "What's a transaction hash?",
        'preheader' => "The receipt number of the blockchain.",
        'title' => "Your transfer's receipt number",
        'body' => "Every crypto transfer gets a transaction hash: a long string of letters and numbers that identifies it on the blockchain.\n\nYou'll find it in your wallet or exchange history. Paste it into a block explorer and you can see exactly when your transfer happened and where it went.\n\nIf you ever need help with an order, sharing the hash lets us find your transfer instantly.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "banks-we-pay",
        'subject' => "OPay, PalmPay, Kuda or a bank: we pay them all",
        'preheader' => "Choose where your money lands.",
        'title' => "Paid where you want it",
        'body' => "Velcro pays out to Nigerian banks and to popular apps like OPay, PalmPay, Kuda and Moniepoint.\n\nPick yours from the list, enter your account number, and we show the account name so you know it's right before you send.\n\nNext time, it's saved: one tap and you're ready.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "account-name",
        'subject' => "Why we show the name before you send",
        'preheader' => "So your money never goes to the wrong account.",
        'title' => "A name check on every payout",
        'body' => "When you enter your account number, Velcro looks up the name on the account and shows it to you.\n\nIf the name isn't yours, or isn't who you expect, stop and check the number and bank before you send anything.\n\nIt's a small step that keeps your money going exactly where you meant it to.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "qr-codes",
        'subject' => "Scan the QR code, skip the typos",
        'preheader' => "The quickest way to get an address right.",
        'title' => "Scan, don't type",
        'body' => "Every Velcro order shows your deposit address as a QR code.\n\nIf you're sending from another phone or a wallet app with a scanner, scan it instead of copying. There's nothing to type and nothing to get wrong.\n\nStill copying? Use the copy button, and check the first and last few characters after you paste.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "eth-sol",
        'subject' => "Selling ETH or SOL? Same three steps",
        'preheader' => "Not just stablecoins.",
        'title' => "ETH and SOL to naira",
        'body' => "Holding Ethereum or Solana? Cashing them out works exactly like stablecoins.\n\nChoose ETH or SOL, add your bank, and send to your deposit address. We show the rate before you send, and email you the moment you're paid.\n\nRemember: SOL goes on the Solana network, and ETH on Ethereum.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "thank-you",
        'subject' => "Thank you for being here",
        'preheader' => "A quick note from the Velcro team.",
        'title' => "Thank you",
        'body' => "We just wanted to say thank you for being part of Velcro.\n\nEvery order, every message to support and every friend you've told helps us make Velcro better, faster and simpler for everyone.\n\nWe're glad you're here.",
        'cta_label' => "Visit Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "feedback",
        'subject' => "What should Velcro build next?",
        'preheader' => "We'd love to hear your ideas.",
        'title' => "Your ideas shape Velcro",
        'body' => "Is there a coin, a country or a feature you wish Velcro had? Something that could be simpler?\n\nTell us. Message our team on WhatsApp from the Velcro site, or write to support@usevelcro.com.\n\nWe read every message, and many of the things you see on Velcro today started as a customer's idea.",
        'cta_label' => "Contact us",
        'cta_url' => "https://ramp.usevelcro.com/contact",
    ],
    [
        'key' => "small-amounts",
        'subject' => "Cashing out a small amount? Go ahead",
        'preheader' => "Small orders are welcome.",
        'title' => "No amount is too small",
        'body' => "You don't need to wait until you have a big balance. Velcro handles small orders just as quickly as big ones.\n\nThe minimum for your coin and country is shown right under the amount box, so you know before you start.\n\nCash out what you need, when you need it.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "buy-usdt",
        'subject' => "Buy USDT with a bank transfer",
        'preheader' => "Digital dollars in your wallet, without a card.",
        'title' => "Get USDT the simple way",
        'body' => "Need USDT? Open the Bank to crypto tab on Velcro, choose USDT and the network your wallet uses, and paste your address.\n\nPay the amount by bank transfer from any bank app. When it lands, we send your USDT and email you the details.\n\nNo card, and no waiting for someone to release your coins.",
        'cta_label' => "Open Bank to crypto",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "pay-abroad",
        'subject' => "Need to pay someone abroad in crypto?",
        'preheader' => "Buy USDT here, then send it on from your wallet.",
        'title' => "Paying abroad, simplified",
        'body' => "Many people abroad accept USDT or USDC: for school fees, suppliers, or services.\n\nBuy stablecoins on Velcro with a bank transfer, straight into your own wallet. Then send them from your wallet to the person you're paying.\n\nCheck their address and network carefully before you send. Crypto transfers can't be reversed.",
        'cta_label' => "Open Bank to crypto",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "referral-payout",
        'subject' => "How your referral earnings are paid",
        'preheader' => "Withdraw your earnings in USDC.",
        'title' => "Getting your referral earnings",
        'body' => "Every successful order made through your Velcro link adds to your referral earnings.\n\nWhen you're ready, open Rewards in the Velcro menu, enter a USDC address, and confirm with the code we email you. We send your earnings in USDC.\n\nYou can follow every referral and what you've earned right there.",
        'cta_label' => "Open Rewards",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "email-codes",
        'subject' => "Why we send you codes",
        'preheader' => "A quick check that keeps your account details private.",
        'title' => "Codes that protect you",
        'body' => "When you open your order history or Rewards on a new device, Velcro emails you a short code.\n\nIt proves the email is yours, so nobody who simply knows your address can see your orders or touch your earnings.\n\nCodes expire after a few minutes. Never share them with anyone.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "crypto-words",
        'subject' => "Crypto words, explained in one line each",
        'preheader' => "A tiny glossary for everyday crypto.",
        'title' => "Crypto words, made simple",
        'body' => "Wallet: an app that holds your crypto. Address: where crypto is sent, like an account number. Network: the blockchain a transfer travels on.\n\nStablecoin: crypto designed to stay worth about one dollar, like USDT and USDC. Network fee: what the blockchain charges to process a transfer.\n\nTransaction hash: the receipt number of a transfer. Seed phrase: the master key to your wallet. Never share it.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "myth-complicated",
        'subject' => "Myth: crypto is complicated",
        'preheader' => "Cashing out takes three steps.",
        'title' => "It's simpler than it sounds",
        'body' => "Crypto has a lot of jargon, but turning it into naira doesn't need any of it.\n\nOn Velcro: pick your coin, add your bank, and send to the address we show you. We check the account name for you and email you when it's paid.\n\nThat's it. No trading screens, no order books, no strangers to negotiate with.",
        'cta_label' => "Try it",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "myth-slow",
        'subject' => "Myth: cashing out takes days",
        'preheader' => "Try about 30 seconds.",
        'title' => "Faster than you think",
        'body' => "Some people still think turning crypto into naira means waiting days for a buyer to release funds.\n\nOn Velcro, when you send stablecoins in Nigeria, the money is usually in your bank account within about 30 seconds of your crypto arriving.\n\nNo waiting on another person, and no chasing anyone for your money.",
        'cta_label' => "Try it",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "myth-app",
        'subject' => "Myth: you need another app",
        'preheader' => "Velcro works in your phone browser.",
        'title' => "No download needed",
        'body' => "You don't need to download anything to use Velcro. It works in the browser on any phone or computer.\n\nWant it one tap away? Add it to your home screen from the menu, and it opens just like an app.\n\nLess storage, fewer updates, same Velcro.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "inbox-updates",
        'subject' => "Every step, in your inbox",
        'preheader' => "We email you when your order starts and when it's paid.",
        'title' => "Updates you can count on",
        'body' => "When you start an order, Velcro emails you the details, including where to send and your reference.\n\nWhen it's paid, you get a receipt with the amounts, the rate and the account it went to.\n\nSo you can close the page and get on with your day. We'll let you know.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "fresh-address",
        'subject' => "Start a new order each time",
        'preheader' => "Each deposit address is made for one order.",
        'title' => "One order, one address",
        'body' => "Each Velcro order gives you its own deposit address, made for that order.\n\nDon't save it and send to it again later. Start a new order each time you want to cash out, so your money is matched to the right order and paid quickly.\n\nIt only takes a few seconds, and your saved account fills in your bank details for you.",
        'cta_label' => "Start an order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "expired-order",
        'subject' => "Order timer ran out? Start a fresh one",
        'preheader' => "And if you already sent, we keep watching.",
        'title' => "When the timer runs out",
        'body' => "Each order has a window to send your crypto. If it closes before you send, just start a new order. It takes a few seconds.\n\nAlready sent, but a little late? Velcro keeps watching your deposit address for a day and asks for USDT and USDC deposits to be paid out automatically.\n\nFor anything else, message support with your reference and we'll help.",
        'cta_label' => "Start a new order",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
    [
        'key' => "real-velcro-email",
        'subject' => "How to spot a real Velcro email",
        'preheader' => "Three quick checks.",
        'title' => "Is it really Velcro?",
        'body' => "Real Velcro emails come from an @usevelcro.com address and link only to usevelcro.com.\n\nWe never ask for your seed phrase, your password or a code we've sent you. And we never ask you to send money to a person.\n\nIf an email or message fails any of these, don't click its links. Forward it to support@usevelcro.com.",
        'cta_label' => "Open Velcro",
        'cta_url' => "https://ramp.usevelcro.com/",
    ],
];

const EMAIL_SERIES_DEFAULTS = ['enabled' => false, 'days' => [1, 3, 5], 'hour' => 10, 'audience' => 'all', 'next' => 0, 'off' => [], 'last_date' => '', 'history' => []];
const EMAIL_SERIES_TZ = 'Africa/Lagos';

function emailSeriesSettings(): array
{
    $s = loadSettings()['email_series'] ?? [];
    return array_merge(EMAIL_SERIES_DEFAULTS, is_array($s) ? $s : []);
}

function emailSeriesSave(array $series): bool
{
    $settings = loadSettings();
    $settings['email_series'] = $series;
    return saveSettings($settings);
}

/** Whether the feature an email is about is switched on. */
function emailSeriesAvailable(array $e): bool
{
    switch ($e['requires'] ?? '') {
        case 'swap':
            return function_exists('swapsEnabled') && swapsEnabled() && function_exists('swapAccess') && swapAccess()['ok'] === true;
        case 'dedicated':
            return function_exists('dedicatedEnabled') && dedicatedEnabled();
        case 'paylinks':
            return function_exists('paymentLinksEnabled') && paymentLinksEnabled();
        case 'countries':
            return count(array_filter((array) (loadSettings()['enabled_countries'] ?? []))) > 1;
        default:
            return true;
    }
}

/** The email with its placeholders filled in. */
function emailSeriesFill(array $e): array
{
    $fee = rtrim(rtrim(number_format((float) (loadSettings()['referral_fee'] ?? 0.3), 2), '0'), '.');
    foreach (['subject', 'preheader', 'title', 'body'] as $k) {
        $e[$k] = str_replace('{referral_fee}', $fee, (string) ($e[$k] ?? ''));
    }
    // Its header picture, made for each email: email-assets/series/<key>.jpg (?v= changes when the picture does).
    $file = __DIR__ . '/../email-assets/series/' . $e['key'] . '.jpg';
    $e['image_url'] = is_file($file) ? EMAIL_SITE_URL . '/email-assets/series/' . $e['key'] . '.jpg?v=' . filemtime($file) : null;
    return $e;
}

/** [index, email] of the next email to send from position $from, skipping ones switched off; null if none can go. */
function emailSeriesPickNext(array $s, ?int $from = null): ?array
{
    $count = count(EMAIL_SERIES);
    $start = (($from ?? (int) $s['next']) % $count + $count) % $count;
    for ($i = 0; $i < $count; $i++) {
        $idx = ($start + $i) % $count;
        $e = EMAIL_SERIES[$idx];
        if (!in_array($e['key'], (array) $s['off'], true) && emailSeriesAvailable($e)) {
            return [$idx, emailSeriesFill($e)];
        }
    }
    return null;
}

function emailSeriesFind(string $key): ?array
{
    foreach (EMAIL_SERIES as $e) {
        if ($e['key'] === $key) {
            return emailSeriesFill($e);
        }
    }
    return null;
}

/** Who gets the series: the campaign audience, minus throwaway inboxes and Velcro's own addresses. */
function emailSeriesAudience(string $source): array
{
    $source = in_array($source, ['all', 'uploaded', 'transactions'], true) ? $source : 'all';
    return array_values(array_filter(campaignAudience($source), static function (string $email): bool {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        if (function_exists('isVelcroEmail') && isVelcroEmail($email)) {
            return false;
        }
        return !(function_exists('isDisposableDomain') && $domain !== '' && isDisposableDomain($domain));
    }));
}

/** Queues one email of the series as a campaign. Returns [campaign id, recipients]. */
function emailSeriesStart(array $e, string $audience): array
{
    ensureCampaignSchema();
    $emails = emailSeriesAudience($audience);
    if (!$emails) {
        return [0, 0];
    }
    $id = (int) Database::insert('email_campaigns', [
        'subject' => $e['subject'],
        'preheader' => $e['preheader'],
        'title' => $e['title'],
        'body' => $e['body'],
        'image_url' => $e['image_url'] ?? null,
        'cta_label' => $e['cta_label'],
        'cta_url' => $e['cta_url'],
    ]);
    $insert = str_contains((string) Database::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME), 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    foreach ($emails as $email) {
        Database::safeExecute("{$insert} INTO `email_campaign_recipients` (`campaign_id`, `email`) VALUES (:cid, :em)", ['cid' => $id, 'em' => $email]);
    }
    return [$id, count($emails)];
}

/** Sends the next email now (cron when it's due, or the admin's "Send the next one now"). Returns the campaign id, or 0. */
function emailSeriesSendNext(string $by = 'cron', ?int $now = null): int
{
    $s = emailSeriesSettings();
    $pick = emailSeriesPickNext($s);
    if (!$pick) {
        return 0;
    }
    [$idx, $e] = $pick;
    [$id, $recipients] = emailSeriesStart($e, (string) $s['audience']);
    $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(EMAIL_SERIES_TZ))->format('Y-m-d');
    $s['next'] = ($idx + 1) % count(EMAIL_SERIES);
    $s['last_date'] = $today;
    array_unshift($s['history'], ['date' => $today, 'key' => $e['key'], 'subject' => $e['subject'], 'campaign_id' => $id, 'recipients' => $recipients, 'by' => $by]);
    $s['history'] = array_slice($s['history'], 0, 40);
    emailSeriesSave($s);
    auditLog('EMAIL_SERIES_SENT', ['key' => $e['key'], 'campaign_id' => $id, 'recipients' => $recipients, 'by' => $by]);
    return $id;
}

/** Cron: starts today's email when the series is on, today is a send day, and it's past the send hour (Lagos time). */
function emailSeriesTick(?int $now = null): int
{
    $s = emailSeriesSettings();
    if (empty($s['enabled']) || !mailConfigured()) {
        return 0;
    }
    $t = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(EMAIL_SERIES_TZ));
    if (!in_array((int) $t->format('N'), array_map('intval', (array) $s['days']), true)
        || (int) $t->format('G') < (int) $s['hour']
        || $s['last_date'] === $t->format('Y-m-d')) {
        return 0;
    }
    return emailSeriesSendNext('cron', $now ?? time());
}

function registerEmailSeriesRoutes(Router $router): void
{
    $router->get('/api/admin/email-series', function () {
        requireAdminAuth();
        $s = emailSeriesSettings();
        $next = emailSeriesPickNext($s);
        jsonResponse([
            'success' => true,
            'enabled' => (bool) $s['enabled'],
            'days' => array_map('intval', (array) $s['days']),
            'hour' => (int) $s['hour'],
            'audience' => (string) $s['audience'],
            'audience_size' => count(emailSeriesAudience((string) $s['audience'])),
            'mail_ready' => mailConfigured(),
            'next_key' => $next[1]['key'] ?? null,
            'history' => $s['history'],
            'emails' => array_map(static function ($e) use ($s) {
                $e = emailSeriesFill($e);
                return [
                    'key' => $e['key'],
                    'subject' => $e['subject'],
                    'preheader' => $e['preheader'],
                    'requires' => $e['requires'] ?? null,
                    'image_url' => $e['image_url'] ?? null,
                    'available' => emailSeriesAvailable($e),
                    'off' => in_array($e['key'], (array) $s['off'], true),
                ];
            }, EMAIL_SERIES),
        ]);
    });

    $router->post('/api/admin/email-series/settings', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $s = emailSeriesSettings();
        $s['enabled'] = (bool) body($b, 'enabled', $s['enabled']);
        $days = array_values(array_unique(array_filter(array_map('intval', (array) body($b, 'days', $s['days'])), static fn ($d) => $d >= 1 && $d <= 7)));
        if (!$days) {
            jsonResponse(['success' => false, 'error' => 'Choose at least one day.'], 400);
        }
        sort($days);
        $s['days'] = $days;
        $hour = (int) body($b, 'hour', $s['hour']);
        $s['hour'] = $hour >= 0 && $hour <= 23 ? $hour : 10;
        $audience = (string) body($b, 'audience', $s['audience']);
        $s['audience'] = in_array($audience, ['all', 'uploaded', 'transactions'], true) ? $audience : 'all';
        if (!emailSeriesSave($s)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the settings'], 500);
        }
        auditLog('EMAIL_SERIES_SETTINGS', ['enabled' => $s['enabled'], 'days' => $s['days'], 'hour' => $s['hour'], 'audience' => $s['audience']]);
        jsonResponse(['success' => true]);
    });

    // Leave one email out of the series (or put it back).
    $router->post('/api/admin/email-series/email', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $key = (string) body($b, 'key', '');
        if (!emailSeriesFind($key)) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        $s = emailSeriesSettings();
        $off = array_values(array_diff((array) $s['off'], [$key]));
        if ((bool) body($b, 'off', false)) {
            $off[] = $key;
        }
        $s['off'] = $off;
        emailSeriesSave($s);
        jsonResponse(['success' => true]);
    });

    $router->get('/api/admin/email-series/preview', function () {
        requireAdminAuth();
        $e = emailSeriesFind((string) query('key', ''));
        if (!$e) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        [$html] = renderCampaign($e, 'preview@usevelcro.com');
        jsonResponse(['success' => true, 'subject' => $e['subject'], 'html' => $html]);
    });

    $router->post('/api/admin/email-series/test', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $e = emailSeriesFind((string) body($b, 'key', ''));
        $to = strtolower(trim((string) body($b, 'email', '')));
        if (!$e) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        if (!isValidEmail($to)) {
            jsonResponse(['success' => false, 'error' => 'Enter an email address to send the test to.'], 400);
        }
        if (!mailConfigured()) {
            jsonResponse(['success' => false, 'error' => 'Email is not configured on the server'], 503);
        }
        [$html, $text] = renderCampaign($e, $to);
        if (!sendEmailTo($to, '[Test] ' . $e['subject'], $html, $text, CAMPAIGN_FROM_NAME)) {
            jsonResponse(['success' => false, 'error' => 'The test email could not be sent.'], 502);
        }
        jsonResponse(['success' => true]);
    });

    $router->post('/api/admin/email-series/send-now', function () {
        requireAdminAuth();
        if (!mailConfigured()) {
            jsonResponse(['success' => false, 'error' => 'Email is not configured on the server'], 503);
        }
        $id = emailSeriesSendNext('admin');
        if ($id === 0) {
            jsonResponse(['success' => false, 'error' => 'Nothing to send: no recipients, or every email is switched off.'], 400);
        }
        jsonResponse(['success' => true, 'campaign_id' => $id]);
    });
}
