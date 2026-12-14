<?php
namespace Proofhound;

// One list of the words a newcomer may not know, each explained in one plain sentence. The website marks the
// first use of each word on a page so a tap explains it (public/assets/js/app.js, glossary), /words lists them
// all, and the Telegram bot's /words shows the entries marked 'bot'. One explanation per word, everywhere.
class Glossary
{
    // key => [title, explanation, words it matches on a page (longest first wins), group, shown in the bot]
    const WORDS = [
        'tiny-prices' => ['Tiny prices', "\$0.0\u{2085}1902 is short for \$0.000001902: the small number counts the zeros after the decimal point.", [], 'Prices and trading', true],
        'market-cap' => ['Market cap', 'The price times the number of tokens in circulation. FDV counts every token that will ever exist.', ['market cap', 'FDV', 'fully diluted'], 'Prices and trading', true],
        'liquidity' => ['Liquidity', 'The money sitting in trading pools. When it is low, your own sale moves the price a lot, and a big sale may not go through.', ['liquidity', 'DEX liquidity'], 'Prices and trading', true],
        'volume' => ['Volume', 'How much was bought and sold in a period.', ['24h volume'], 'Prices and trading', true],
        'pool' => ['Trading pool', 'A pot holding two tokens, for example SOL and the token, that people trade against. Its size sets how much a trade moves the price.', ['trading pools', 'trading pool', 'pools'], 'Prices and trading', false],
        'dex' => ['DEX', 'A trading app that runs on the blockchain itself, such as Raydium, Orca or PumpSwap. People trade against its pools instead of with a company.', ['DEXes', 'DEX'], 'Prices and trading', false],
        'jupiter' => ['Jupiter', 'The app most Solana trades go through. Proofhound asks it for a real price for your trade; nothing is bought unless you sign.', ['Jupiter'], 'Prices and trading', false],
        'coingecko' => ['CoinGecko', 'The crypto data service that every price, pool and wallet figure here comes from.', ['CoinGecko'], 'Prices and trading', false],
        'price-impact' => ['Price impact', 'How much your own trade moves the price. A high number means you get a worse price than the one shown.', ['price impact'], 'Prices and trading', false],
        'slippage' => ['Slippage', 'How far the price may move between the quote and the moment your trade goes through before it is cancelled.', ['slippage'], 'Prices and trading', false],
        'round-trip' => ['Buying and selling right away', 'What you would lose by buying and selling at once, from fees and from moving the price. A high number means selling is expensive.', ['round-trip cost', 'sell-back', 'selling it back'], 'Prices and trading', true],
        'sol' => ['SOL', 'The coin of the Solana network. You need a little of it to pay fees.', [], 'Prices and trading', true],
        'stablecoin' => ['Stablecoin', 'A token meant to stay at $1, such as USDC.', ['stablecoins', 'stablecoin'], 'Prices and trading', true],
        'depeg' => ['Peg', 'The $1 a stablecoin is meant to stay at. A stablecoin that loses it has "lost its peg".', ['peg'], 'Prices and trading', false],
        'limit-dca' => ['Limit order and DCA', 'A limit order buys when the price reaches your target. DCA buys a fixed amount on a schedule.', ['limit order', 'DCA'], 'Prices and trading', true],
        'futures' => ['Futures bets', 'Bets on where a price goes, often with borrowed money. They can move the real price when many people bet the same way.', ['futures', 'perpetuals', 'perps'], 'Prices and trading', false],
        'funding' => ['Funding rate', 'A small fee one side of a futures bet pays the other. Positive means more people bet on the price going up.', ['funding rate', 'funding'], 'Prices and trading', false],
        'open-interest' => ['Open interest', 'The total size of futures bets still open on a coin.', ['open interest'], 'Prices and trading', false],
        'rsi' => ['RSI', 'A 0 to 100 measure of how fast the price moved lately. Above 70 it rose fast, below 30 it fell fast.', ['RSI'], 'Prices and trading', false],
        'support' => ['Support and resistance', 'Support is a price where buyers stepped in before; resistance is one where sellers did. Prices often pause there, but they can break through.', ['nearest support', 'support levels', 'resistance'], 'Prices and trading', false],
        'holders' => ['Holders', 'The wallets that own the token. If a few wallets own most of it, they can crash the price by selling.', ['top 10 holders', 'big holders', 'holders'], 'Safety', true],
        'mint-authority' => ['Create more tokens (mint authority)', 'If the creator kept this right, they can print new tokens and make yours worth less.', ['mint authority', 'printing new tokens'], 'Safety', true],
        'freeze-authority' => ['Freeze (freeze authority)', 'If the creator kept this right, they can lock the tokens in your wallet so you cannot sell.', ['freeze authority', 'freezing your tokens'], 'Safety', true],
        'mint' => ['Token address (mint)', 'The token\'s own address on Solana, like an ID number. Two tokens can share a name, never an address.', ['mint address', 'token address', 'mint'], 'Safety', false],
        'honeypot' => ['Honeypot', 'A token built so you can buy it but not sell it.', ['honeypot'], 'Safety', true],
        'rug-pull' => ['Rug pull', 'The people behind a token pull the money out or dump their tokens, and the price collapses.', ['rug pull', 'rugged'], 'Safety', true],
        'token-2022' => ['Hidden token rules (Token-2022)', 'A newer kind of Solana token that can carry built-in rules, such as a fee on every transfer or a way to move tokens out of your wallet.', ['Token-2022', 'hidden token rules', 'permanent delegate'], 'Safety', false],
        'wash' => ['Wash trading', 'Trading with yourself to make a token look busier than it is.', ['wash trading', 'real or fake trading'], 'Safety', false],
        'copycat' => ['Copycat', 'A token that uses the same name or ticker as a known one to fool buyers.', ['copycat', 'copycats'], 'Safety', false],
        'gt-score' => ['GeckoTerminal trust score', 'CoinGecko\'s 0 to 100 score of a token\'s basics on the blockchain, such as its pools and its holders. Higher is better.', ['GeckoTerminal trust score', 'trust score'], 'Safety', false],
        'risk-score' => ['Risk score', '0 to 100 from Proofhound\'s checks, higher is riskier: Low, Moderate, High or Critical.', ['risk score'], 'Safety', true],
        'graduation' => ['Graduation', 'Launchpad tokens, such as Pump.fun ones, start on a simple price curve. When enough is bought, they move to a normal trading pool.', ['graduation', 'graduated', 'graduate', 'bonding curve'], 'New tokens', true],
        'launchpad' => ['Launchpad', 'A site where anyone can create a token in a minute, such as Pump.fun. Most of these tokens die quickly.', ['launchpads', 'launchpad'], 'New tokens', false],
        'sniper' => ['Sniper', 'A wallet, usually a bot, that bought the moment the token launched.', ['snipers', 'sniper'], 'New tokens', true],
        'bundle' => ['Bundle', 'Many wallets buying together right at launch, often run by one person to hide how much they own.', ['bundled', 'bundle'], 'New tokens', true],
        'whale' => ['Whale', 'A wallet that holds a very large amount of a token, enough to move its price.', ['whales', 'whale'], 'Wallets and people', false],
        'smart-money' => ['Smart money', 'Wallets with a record of buying tokens early that later went up.', ['smart money'], 'Wallets and people', false],
        'pnl' => ['PnL', 'Profit and loss: how much a wallet made or lost.', ['PnL'], 'Wallets and people', false],
        'wallet' => ['Wallet', 'An app such as Phantom or Solflare that holds your tokens. Only you can sign what leaves it.', ['wallet address'], 'Wallets and people', false],
        'market-mood' => ['Market mood', 'Risk-on means buyers are confident. Risk-off means the market is falling, and the practice robots stop buying.', ['market mood', 'risk-off', 'risk-on'], 'The market', true],
        'practice' => ['Practice account', 'Trading with pretend money at real prices, so you can learn without risking anything.', ['practice account', 'pretend money', 'paper'], 'Proofhound', false],
        'evidence' => ['Evidence tag', 'The small tag such as E7 next to a number. Tap it to see where the number came from and when it was read.', ['evidence tag', 'source tags', 'evidence'], 'Proofhound', false],
        'ledger' => ['Evidence ledger', 'The list of every number in a report with the exact data it came from.', ['evidence ledger', 'ledger'], 'Proofhound', false],
        'traced' => ['Figures traced', 'How many of the numbers in a report were matched to a stored source. All of them, or the report is marked.', ['figures traced'], 'Proofhound', false],
        'receipt' => ['Receipt on Solana', 'A fingerprint of the report written to Solana mainnet by the agent\'s own key, so anyone can check it was not changed later.', ['receipt', 'signed on Solana'], 'Proofhound', false],
        'devnet' => ['Devnet', 'Solana\'s free test network. Receipts written before December 15, 2026 are there; new receipts go to mainnet.', ['devnet'], 'Proofhound', false],
        'mainnet' => ['Mainnet', 'The real Solana network, where real money moves.', ['mainnet'], 'Proofhound', false],
        'hash' => ['Hash', 'A short fingerprint of a file. Change one character and the fingerprint changes completely.', ['SHA-256', 'hash'], 'Proofhound', false],
        'attestation' => ['Saved verdict (attestation)', 'A verdict written to Solana in a standard form that any app can read.', ['attestation', 'saved verdict'], 'Proofhound', false],
        'blink' => ['Blink', 'A button for a Solana action, such as buy or sell, that works from a link, a post or a chat.', ['Blinks', 'Blink'], 'For developers', false],
        'mcp' => ['MCP', 'A standard way for other AI agents to use Proofhound\'s tools.', ['MCP'], 'For developers', false],
        'agent' => ['Agent', 'A program that reads data, decides what to check next and writes the answer on its own.', ['agents', 'agent'], 'Proofhound', false],
    ];

    // For the website: key => [title, explanation, words].
    public static function forPage(): array
    {
        $out = [];
        foreach (self::WORDS as $k => $w) {
            if ($w[2]) {
                $out[$k] = [$w[0], $w[1], $w[2]];
            }
        }
        return $out;
    }

    // For /words: group => [[key, title, explanation]].
    public static function grouped(): array
    {
        $g = [];
        foreach (self::WORDS as $k => $w) {
            $g[$w[3]][] = [$k, $w[0], $w[1]];
        }
        return $g;
    }

    // For the bot's /words: [title, explanation], in the bot's order.
    public static function forBot(): array
    {
        $out = [];
        foreach (self::WORDS as $w) {
            if ($w[4]) {
                $out[] = [$w[0], $w[1]];
            }
        }
        return $out;
    }
}
