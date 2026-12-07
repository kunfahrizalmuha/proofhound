<?php
namespace Proofhound;

use Proofhound\Skills\Registry;

// Everything Proofhound can do, in one list: the built-in features and every registry skill
// (found automatically), each with a guide. The data sources of each entry are read from its
// code, so the guide stays true when the code changes.
class Catalog
{
    const CATS = ['Research', 'Trading', 'Market', 'Portfolio', 'Account', 'Alerts', 'Agents', 'Trust', 'For developers'];

    // Guides for registry skills, by kind. A skill without one still gets a guide built from its meta.
    const SKILL_GUIDES = [
        'regime' => ['cat' => 'Market',
            'use' => ['Website: tap Run now on the All agents page (/skills), or ask "is the market risk-on?" on the home page.', 'Bot: tap All agents, then Market mood, or send /regime.', 'It also runs every hour on its own, and its answer decides whether the practice robots may buy.'],
            'read' => ['The answer is confident (risk-on), mixed (neutral) or nervous (risk-off). Eight signals each vote plus one, zero or minus one.', 'Each signal is a row with its reading, the rule it is held to and its vote. The signals are the market trend over twenty and fifty days, the change over seven and thirty days, the fall from the ninety-day peak, trading activity, SOL against the whole market and Bitcoin\'s share of the market.', 'While the mood is risk-off, the rule robot, the AI robot and the autopilot make no new buys.'],
            'note' => 'It reads the whole crypto market from CoinGecko\'s global data, not one token.'],
        'derivs' => ['cat' => 'Market',
            'use' => ['Run it empty for the board of Solana ecosystem coins, or name one coin, for example SOL or JUP.', 'Bot: tap All agents, then Futures bets, or send /funding JUP. You can also ask "SOL funding".'],
            'read' => ['Funding is the fee the two sides of a futures bet pay each other. When it is positive, traders betting on a rise (longs) pay those betting on a fall (shorts).', 'Crowded long or crowded short means most traders bet the same way. It is flagged only when funding passes the limit on more than one exchange.', 'Funding is weighted by open interest, the total value of open bets. Open interest and volume are in US dollars. Basis is shown for context, since exchanges define it differently.'],
            'note' => 'Exchanges that settle funding every hour or every four hours are put on the same scale.'],
        'listings' => ['cat' => 'Market',
            'use' => ['Run it any time: tap Run now on the All agents page, or in the bot tap All agents, then New coins, or send /listings.', 'It also runs every hour on its own and posts what is new since its last run.'],
            'read' => ['The first table is the coins CoinGecko listed most recently, with the Solana ones marked.', 'The newest Solana coins get a quick token check: risk level, the money in their trading pools and how much they trade.', 'New does not mean safe. Read each coin\'s checks before anything else.']],
        'venues' => ['cat' => 'Trading',
            'use' => ['Name a coin: a ticker, a CoinGecko id or a Solana token address.', 'Bot: tap All agents, then Best place to sell, or send /venues JUP. You can also ask "where to sell JUP?".'],
            'read' => ['Exchanges and Solana trading pools are ranked by what a sale would cost you: the gap between the buy and sell price plus how much the order book can take, or the Jupiter price impact on Solana.', 'The price gap compares the exchange with the most depth against the price in Solana trading pools.', 'Places with stale prices, odd prices or a low trust score are listed so you can avoid them.']],
        'xstocks' => ['cat' => 'Market',
            'use' => ['Run it empty for the board of stock tokens on Solana, or name one, for example TSLAx.', 'Bot: tap All agents, then Stocks on Solana, or send /xstocks.', 'It also runs every four hours and posts when a large one drifts away from its CoinGecko price.'],
            'read' => ['Each stock token shows the CoinGecko price, the price in Solana trading pools and the gap between them.', 'The cost to sell is a real Jupiter quote for a sale of about one thousand dollars.', 'Little money in the pools and large gaps are flagged.'],
            'note' => 'Stock market opening hours and company events, such as splits, are not taken into account.'],
        'treasuries' => ['cat' => 'Market',
            'use' => ['Run it any time: tap Run now on the All agents page, or in the bot tap All agents, then Companies holding SOL, or send /treasuries.', 'It also runs once a day and posts when a company buys or sells SOL.'],
            'read' => ['Companies are listed by how much SOL they hold, with its value, their share of all SOL and what they paid where it is known.', 'The change column compares with the previous check. The first run has nothing to compare with.']],
        'whales' => ['cat' => 'Research',
            'use' => ['Name a token. Bot: tap Whale watch under a token card, or send /whales BONK. You can also ask "whales of BONK".', 'Run it again later: the second run shows what changed.'],
            'read' => ['The first run saves a snapshot of the biggest holders. Later runs show who bought more, who sold some, who is new in the top list and who left it.', 'Concentration is the share of all tokens the top ten holders own.', 'Holders joining or leaving shows whether the number of holders is growing or shrinking.', 'Labels such as trading pools come from CoinGecko when it has them.']],
        'nft' => ['cat' => 'Research',
            'use' => ['Name a Solana collection, for example Mad Lads, or run it empty for the board of Solana NFT collections.', 'Bot: tap All agents, then NFT check, or send /nft Mad Lads.'],
            'read' => ['Each check covers one thing: the floor (the lowest price) over time, trading against its own average, holders per item, and the fall from the high.', 'How fresh the data is gets checked first. If CoinGecko stopped updating the collection, the report says so before anything else.']],
        'coach' => ['cat' => 'Portfolio',
            'use' => ['Paste a wallet address, or leave it empty to coach your practice account.', 'Bot: tap How am I doing? on the Practice account screen, or send /coach and a wallet address. You can also ask "coach my portfolio".'],
            'read' => ['The check-up covers what it is worth, profit and loss, the largest holding, the stablecoin cushion, and the best and worst holdings.', 'Coach notes are things to think about, never orders: too much in one token, no stablecoin cushion, a High risk verdict on something you hold, or a big loss against what you paid.', 'The headlines are the ones about your largest holdings.']],
        'timemachine' => ['cat' => 'Portfolio',
            'use' => ['Describe it in your own words: "$100 of JUP since 2025-01-01" or "BONK 1 year ago monthly".', 'Bot: tap All agents, then What if I had bought, or send /timemachine. You can also ask "what if I bought $100 of JUP a year ago?".'],
            'read' => ['A one-time buy against buying every week or month (DCA), with the same money in Bitcoin and in SOL beside it.', 'Drawdown is the worst fall you would have sat through.', 'Prices are CoinGecko daily closing prices. Fees are not included.']],
        'liquidity' => ['cat' => 'Research',
            'use' => ['Name a token: a ticker or a token address, for example BONK.', 'Website: tap More checks on a token report, or ask "who pulled the liquidity on WIF?" on the home page.', 'Bot: tap More checks under a token card, then Rug pull watch, or send /rugwatch BONK.'],
            'read' => ['A rug pull is when the people behind a token take most of the money out of its trading pools at once, so holders can barely sell.', 'The main check is the share of a pool\'s money taken out in the last day: half or more fails, a fifth or more needs caution.', 'Each withdrawal shows the wallet that made it, with a link to scan that wallet.', 'CoinGecko records money going in and out only on some DEXes, such as PumpSwap and Meteora DAMM v2. Pools elsewhere are listed as not watched.'],
            'note' => 'Big tokens often trade on DEXes CoinGecko does not record for this, so the watch is most useful for young tokens.'],
        'traders' => ['cat' => 'Research',
            'use' => ['Name a token: a ticker or a token address, for example JUP.', 'Website: tap More checks on a token report, or ask "who made the most money on JUP?" on the home page.', 'Bot: tap More checks under a token card, then Top traders, or send /traders JUP.'],
            'read' => ['Profit taken is money a trader already made by selling. Paper profit is what they would make selling what they still hold today.', 'Winners cashing out needs caution when most of the ten biggest winners sold most of what they bought.', 'What the winners paid against the price now shows how early they were. Far below today\'s price means they have a lot of profit they could take.', 'Biggest buyers in profit counts how the people who spent the most are doing. Tap a wallet to scan it.'],
            'note' => 'CoinGecko\'s top trader data is in Beta and covers only some tokens.'],
        'chart' => ['cat' => 'Research',
            'use' => ['Name a token: a ticker or a Solana token address, for example BONK.', 'Website: ask "chart of BONK" or "RSI of JUP" on the home page, or tap More checks on a token report.', 'Bot: tap More checks under a token card, then Chart check, or send /chart BONK.'],
            'read' => ['Trend: the price against its twenty and fifty day averages. Above both usually means the recent trend is up, below both that it is down.', 'RSI shows how fast the price moved over fourteen days, from 0 to 100. Above 70 it rose fast and often cools off, below 30 it fell fast. It is not a signal to buy or sell.', 'Support is a recent low where buyers stepped in, resistance a recent high where sellers took over. Both can break.', 'Trading this week is compared with the usual week before it. Much less trading means interest is fading.'],
            'note' => 'A chart shows what the price did, not what it will do, and says nothing about safety. Run a token check for the risks.'],
        'swings' => ['cat' => 'Research',
            'use' => ['Name a token, for example WIF, or ask "how volatile is WIF?" or "how much could I lose on JUP?".', 'Website: tap More checks on a token report.', 'Bot: tap More checks under a token card, then Price swings, or send /swings WIF.'],
            'read' => ['The first line shows how far the price moves on a typical day and on a bad day (one day in twenty), in dollars on a 1,000 dollar position.', 'Deepest fall from a high is how far a buyer at the top was down at the worst point.', 'Against SOL and Bitcoin shows whether the token moves with the market: correlation near one means it follows closely, and swings shows how many times as much it moves.', 'It needs about a month of daily prices; with less, the figures are shown but not judged.'],
            'note' => 'The figures describe the last four months. They are not a forecast, and the next bad day can be worse.'],
        'supply' => ['cat' => 'Research',
            'use' => ['Name a coin: a ticker, a CoinGecko id or a Solana token address, for example JUP.', 'Website: tap More checks on a token report, or ask "circulating supply of JUP".', 'Bot: tap More checks under a token card, then Supply check, or send /supply JUP.'],
            'read' => ['The first line says how much of the supply is already in circulation and what the tokens still to come are worth at today\'s price (fully diluted value against market cap).', 'Printing new tokens shows whether anyone can still create more of them on Solana.', 'The last check compares CoinGecko\'s total supply with the supply the token holds on Solana. A coin on several chains cannot be compared, and the report says so.'],
            'note' => 'A token without a CoinGecko page still gets the Solana half, with GeckoTerminal\'s figures.'],
        'network' => ['cat' => 'Market',
            'use' => ['Run it any time: tap Run now on the All agents page (/skills), tap Is Solana busy? on the home page, or ask "is Solana busy?".', 'Bot: tap All agents, then Network check, or send /network.'],
            'read' => ['Block speed and transactions per second for the last ten minutes are compared with the last two hours, so busy means busy compared with earlier today.', 'What a swap costs shows the fee in SOL and in dollars at each priority level. The priority fee is an extra tip that puts your transaction ahead in the queue.', 'If a trade keeps failing, raise the priority to the high level in your wallet or on Jupiter. Most wallets set it for you.'],
            'note' => 'Fees in dollars use CoinGecko\'s SOL price.'],
        'dexes' => ['cat' => 'Market',
            'use' => ['Run it any time: tap Run now on the All agents page (/skills), or ask "which DEX is busiest?" on the home page.', 'Bot: tap All agents, then Busiest DEXes, or send /dexes.', 'It also runs every six hours on its own and posts when a different DEX takes the lead.'],
            'read' => ['A DEX is a trading app on Solana where people swap tokens straight from their wallets, such as Raydium, Orca or Meteora.', 'It starts from the busiest Solana pools on CoinGecko, not every pool. Share is each DEX\'s part of the trading in those pools; money in pools is what they hold to trade against.', 'Pools with a token CoinGecko does not list and almost no money in them, or a fortune priced from that unlisted token, are set aside and shown in their own table. Huge volume on an empty pool is usually bots trading back and forth.', 'The change column compares with the previous run. The first run has nothing to compare with.']],
        'graduated' => ['cat' => 'Market',
            'use' => ['Run it any time: tap Run now on the All agents page (/skills), or ask "which tokens just graduated?".', 'Bot: tap All agents, then Just graduated, or send /graduated.', 'It also runs every hour on its own and posts what it found about the newest graduations.'],
            'read' => ['A launchpad token graduates when its bonding curve fills and its money moves to a normal trading pool. This agent checks the newest ones in their first hours.', 'Each checked token gets a full token check (risk level and failed checks) and a watch on money taken out of its new pools.', 'Graduating is not a sign of safety: most launchpad tokens lose most of their value, many within hours of graduating.', 'Each run checks the newest one or two graduations not checked before; the table lists the rest with a button to check them.']],
        'launchpad' => ['cat' => 'Market',
            'use' => ['Run it any time: tap About to graduate on the home page or Run now on the All agents page (/skills), or ask "what is about to graduate on pump.fun?".', 'Bot: tap All agents, then About to graduate, or send /graduate.', 'It also runs every hour on its own and posts when a token passes 90% of its curve.'],
            'read' => ['New tokens on launchpads such as pump.fun start on a bonding curve: a formula that raises the price with every buy. When the curve is full, the token graduates and its money moves to a normal trading pool.', 'Curve filled is CoinGecko\'s graduation percentage. A curve can empty again when buyers sell.', 'The few closest to graduating get a quick token check with a risk level. Run a full token check before you buy anything.', 'Most launchpad tokens lose most of their value, many within hours. Graduating is not a sign of safety.']],
        'trail' => ['cat' => 'Portfolio',
            'use' => ['Paste a wallet address, for example a top holder from a token check.', 'Website: tap Money trail under More on this wallet on a wallet scan, or ask "who funded <address>?".', 'Bot: tap Money trail under a wallet scan, or send /trail and a wallet address.'],
            'read' => ['Money in and money out are valued at today\'s CoinGecko price, not the price on the day of each transfer.', 'The addresses table shows who the wallet deals with most. An address can be a person, an exchange, an app or a trading pool; scan it to see what it holds.', 'The likely funder is the first address that sent it at least 0.01 SOL in the window. Smaller SOL transfers are dust, often sent to many wallets.', 'Tokens with less than 5,000 USD in their trading pools are counted but not valued.'],
            'note' => 'CoinGecko returns up to 300 transfers from the last 30 days, so a busy wallet\'s window is shorter.'],
        'trades' => ['cat' => 'Portfolio',
            'use' => ['Paste a wallet address, for example one you are thinking of copying.', 'Website: tap Wallet trades under More on this wallet on a wallet scan, or ask "what has this wallet been buying <address>?".', 'Bot: tap Wallet trades under a wallet scan, or send /trades and a wallet address.'],
            'read' => ['Buys and sells are counted and valued at the moment each trade happened, from CoinGecko\'s trade data. Trades CoinGecko flags as anomalous are left out.', 'The tokens it bought most get a quick token check, so you can see whether it buys risky tokens.', 'Trades a day tells you whether a person or a bot is trading. A bot moves too fast to copy by hand.', 'Copying a wallet is risky: you see its trades only after it makes them. Check any token before you buy it.'],
            'note' => 'CoinGecko returns up to 300 trades from the last 30 days, so a busy wallet\'s window is shorter.'],
    ];

    // The built-in features. 'kind' makes it runnable; 'classes' are read for its data sources.
    private static function builtins(): array
    {
        $tr = (int) env('TRADER_INTERVAL_MIN', 15);
        $ai = (int) env('AI_TRADER_INTERVAL_MIN', 60);
        return [
            ['slug' => 'due-diligence', 'label' => 'Token check', 'emoji' => "\u{1F50E}", 'cat' => 'Research', 'kind' => 'token', 'needs' => 'token', 'cmd' => 'check', 'mcp' => 'investigate_token', 'classes' => ['Skills\Token', 'Skills\Launch'],
                'does' => 'A full safety check of one Solana token, to answer: is this token safe? It reads the price, the money in its trading pools (liquidity), who holds it and whether its creator can still print new tokens or freeze yours. Then it tests a real buy and sale on Jupiter. You get a risk level and the warning signs in plain words.',
                'use' => ['Website: start typing a ticker or a name in the box on the home page and pick the token from the list that opens (logo, name, CoinGecko rank or the money in its pools, and its address), or paste a token address.', 'Bot: tap Is this token safe? and pick a token, or just send a ticker or a token address, or /check BONK. The answer is one token card: price, safety, first buyers and links.'],
                'read' => ['The risk level is Low, Moderate, High or Critical, with a score from 0 to 100. Higher is riskier. Every check passes, needs caution or fails, and says why.', 'Read these first, they show traps: Printing new tokens, Freezing your tokens, Hidden token rules, Honeypot test, Selling it back and Selling works from a real wallet (a real holder\'s sale, simulated on Solana with nothing sent).', 'Then the market: Money in trading pools, Money in the pool locked (for young tokens, money that cannot be pulled out), Price impact of a buy, Price versus CoinGecko, Trading activity, Buyers versus sellers, Real or fake trading and Token age.', 'Then the people: Big holders, Creator\'s share, Holders joining or leaving, Real token or copycat, Listed on CoinGecko, GeckoTerminal trust score and Website and socials.', 'For a token under two weeks old you also get Bought up at launch, The creator\'s record and the first buyers as colored squares: green still holds, blue bought more, yellow sold some, red sold everything. Tap a square to see that buyer and its wallet. In the bot, tap a top-holder percentage to scan that wallet.', 'Click any number to see the API call it came from. Check the token again later and the report shows what changed.'],
                'ex' => ['BONK', 'JUP', 'WIF']],
            ['slug' => 'why-it-moved', 'label' => 'Why it moved', 'emoji' => "\u{1F9D0}", 'cat' => 'Research', 'kind' => 'move', 'needs' => 'token', 'cmd' => 'why', 'mcp' => 'explain_move', 'classes' => ['Skills\Move'],
                'does' => 'Explains why a token\'s price went up or down lately. It looks at the sharpest hour, a jump in trading, buyers against sellers, new trading pools, its sector, SOL and the news, and ranks the likely causes.',
                'use' => ['Website: ask "why did WIF move?" in the box on the home page.', 'Bot: tap Why it moved under a token card or in More research, or send /why WIF.'],
                'read' => ['The causes are ranked by how much of the move each one explains.', 'The hourly chart marks the hour with the sharpest move.'],
                'ex' => ['why did WIF move', 'why did BONK pump']],
            ['slug' => 'compare', 'label' => 'Compare tokens', 'emoji' => "\u{2696}\u{FE0F}", 'cat' => 'Research', 'kind' => 'compare', 'needs' => 'query', 'cmd' => 'vs', 'mcp' => 'compare_tokens', 'classes' => ['Skills\Compare'],
                'does' => 'Two or three tokens side by side on ten measures: risk score, money in trading pools, trading, market cap, big holders, number of holders, trust score, the cost of buying and selling right away, price impact and the seven-day price change.',
                'use' => ['Website: type "BONK vs WIF" in the box on the home page.', 'Bot: tap More research, then Compare tokens, or send /vs BONK WIF.'],
                'read' => ['Each row marks the safer or stronger value. The risk level of each token is at the top.'],
                'ex' => ['BONK vs WIF', 'JUP vs RAY vs ORCA']],
            ['slug' => 'launch-forensics', 'label' => 'First buyers at launch', 'emoji' => "\u{1F575}\u{FE0F}", 'cat' => 'Research', 'url' => '/?q=BONK', 'classes' => ['Skills\Launch'],
                'does' => 'For tokens under two weeks old: the launch read on Solana, the first buyers, whether they were brand-new wallets working together (a bundle) or bots that bought the moment it launched (snipers), and how much the creator still holds.',
                'use' => ['It runs on its own inside the token check whenever a token is young enough. There is nothing to set up.', 'Bot: send a young token\'s ticker or address and look for the first buyers on the token card.'],
                'read' => ['Bought up at launch fails when a few wallets took a large share of all tokens in the first second or two.', 'The creator\'s record warns or fails when the creator still holds a large share, made tokens before that died, or made its wallet just for this launch.', 'The colored squares are the first buyers in order: green still holds, blue bought more, yellow sold some, red sold everything. Tap a square to see that buyer.']],
            ['slug' => 'dossier', 'label' => 'Token history', 'emoji' => "\u{1F5C2}\u{FE0F}", 'cat' => 'Research', 'url' => '/t/BONK', 'cmd' => 'dossier',
                'does' => 'Everything Proofhound knows about one token: every report, how its risk score changed over time, what happened after each call, and its verdict saved on Solana.',
                'use' => ['Website: open /t/ followed by a ticker or a token address, for example /t/BONK, or follow the history link on a token report.', 'Bot: tap History under a token card, Token history in More research, or send /dossier BONK.'],
                'read' => ['The score history shows whether the token got safer or riskier. Higher is riskier.', 'Outcomes show what the price did after each past call.']],
            ['slug' => 'post-mortem', 'label' => 'Why it crashed', 'emoji' => "\u{1F480}", 'cat' => 'Research', 'kind' => 'postmortem', 'needs' => 'token', 'cmd' => 'postmortem', 'mcp' => 'post_mortem', 'classes' => ['Skills\PostMortem'],
                'does' => 'What happened to a token that collapsed: a timeline from hourly prices, the money in its trading pools and its price against Proofhound\'s earlier report, and the biggest sellers.',
                'use' => ['Website: ask "what happened to BOME?" on the home page.', 'Bot: tap More research, then Why it crashed, or send /postmortem BOME.', 'It also runs on its own when a token the agent made a call on crashes.'],
                'read' => ['The timeline marks the drop.', 'The comparison shows which warning signs the earlier report had already flagged.'],
                'ex' => ['what happened to BOME']],
            ['slug' => 'ask-report', 'label' => 'Ask about a report', 'emoji' => "\u{1F4AC}", 'cat' => 'Research', 'url' => '/agent',
                'does' => 'Ask follow-up questions about any report. The answer uses only the numbers in that report, each with its source.',
                'use' => ['Website: type your question in the box under any report.', 'Bot: tap Ask about it under a token card.'],
                'read' => ['Answers cite the report\'s own evidence tags, such as [E4].', 'If the report does not cover your question, the answer says so instead of guessing.']],
            ['slug' => 'swap-guard', 'label' => 'Check before you buy', 'emoji' => "\u{1F6E1}\u{FE0F}", 'cat' => 'Trading', 'url' => '/guard', 'cmd' => 'guard', 'mcp' => 'guard_swap', 'classes' => ['Skills\Guard'],
                'does' => 'Checks a buy before you sign it and answers Looks OK to buy, Be careful or Do not buy. It gets the exact price Jupiter would give you, compares it with the CoinGecko price, checks the token for traps such as a honeypot or hidden token rules, and tests that you could sell it back.',
                'use' => ['Website: open /guard, pick a token and how much SOL to spend.', 'Bot: tap Check before I buy and pick a trade, tap Check a buy under a token card, or send /guard 1 JUP (1 SOL of JUP). It also works as a Blink, a buy button you can share.'],
                'read' => ['Looks OK to buy means every check passed. Be careful lists what to look at first. Do not buy means at least one check failed, and the trade is never built.', 'The checks cover a way to trade it, the honeypot test, hidden token rules, whether the creator can still print or freeze tokens, the money in trading pools, what you get against the market price, the price impact of your buy, selling it back and the GeckoTerminal trust score.', 'With the practice account, the buy button makes a pretend trade there.'],
                'ex' => ['guard 1 SOL of JUP']],
            ['slug' => 'exit', 'label' => 'Sell a token', 'emoji' => "\u{1F6AA}", 'cat' => 'Trading', 'url' => '/exit', 'cmd' => 'exit', 'classes' => ['Orders'],
                'does' => 'Sell 25, 50 or 100 percent of a token you hold in one tap (a one-tap exit). You see the price impact before you sign.',
                'use' => ['Website: open /exit for a token, or use the sell button on a report or an alert.', 'Bot: tap Sell under a token card, Sell a token on the Check before I buy screen, or send /exit BONK.'],
                'read' => ['Price impact is how much your own sale lowers the price. A large one is warned before anything is built.', 'With the practice account, it sells your pretend tokens.']],
            ['slug' => 'orders', 'label' => 'Buy later or in parts', 'emoji' => "\u{23F0}", 'cat' => 'Trading', 'url' => '/guard#g-orders', 'cmd' => 'orders', 'classes' => ['Orders'],
                'does' => 'Two kinds of Jupiter orders: a limit order buys when the price reaches your target, and DCA buys a fixed amount on a schedule. An order is built only after Check before you buy allows the token, and it is checked again while it is open.',
                'use' => ['Website: use the orders form on /guard with your wallet connected.', 'Bot: tap My orders on the Check before I buy screen, or send /orders and your wallet address to see your open orders.'],
                'read' => ['An open order is flagged when a newer report turns against the token, with a cancel that takes one signature.'],
                'note' => 'Orders need your own wallet on Solana mainnet. The practice account does not place them.'],
            ['slug' => 'backtest', 'label' => 'Test the robot\'s rules', 'emoji' => "\u{1F4C9}", 'cat' => 'Trading', 'kind' => 'backtest', 'needs' => 'token', 'cmd' => 'backtest', 'mcp' => 'backtest_token', 'classes' => ['Skills\Backtest'],
                'does' => 'Replays the rule robot\'s buy and sell rules on about forty days of hourly prices, with the token\'s real cost of trading on Jupiter, and compares the result with simply holding.',
                'use' => ['Website: ask "backtest the trader on WIF" on the home page.', 'Bot: tap Test the rules under a token card, Test the robot\'s rules in More research, or send /backtest WIF.'],
                'read' => ['Each trade is marked on the chart. The result is compared with buying once and holding.', 'Past results do not predict the future.'],
                'ex' => ['backtest the trader on WIF']],
            ['slug' => 'trading-agent', 'label' => 'Rule robot', 'emoji' => "\u{1F4C8}", 'cat' => 'Trading', 'url' => '/trader', 'cmd' => 'trader', 'mcp' => 'trader_status', 'every' => $tr, 'classes' => ['Trader', 'Skills\Trade'],
                'does' => 'Proofhound\'s own robot that follows fixed rules. It trades a practice book of ten SOL at real Jupiter prices. It buys only when the token check and every buy rule pass, and it sells on fixed exits.',
                'use' => ['Website: open /trader to see its book, every decision and the report behind it.', 'Bot: tap Rule robot, or send /trader. It runs on its own; you do not need to do anything.'],
                'read' => ['It starts with ten SOL. The percentage is its result so far.', 'Every buy, skip and sell links to the report that explains it.', 'It sells at a loss limit, a profit target, a drop from the peak, a time limit, money pulled from the pools or a worse risk rating.', 'It makes no new buys while the market mood is risk-off.']],
            ['slug' => 'ai-trader', 'label' => 'AI robot', 'emoji' => "\u{2728}", 'cat' => 'Trading', 'url' => '/trader?book=ai', 'cmd' => 'aitrader', 'every' => $ai, 'classes' => ['Skills\AiTrade'],
                'does' => 'A second, separate practice book run by an AI (a language model). It reads CoinGecko data and suggests trades with its reasons. A reason with a number it cannot source is thrown out, and every buy must still pass the buy rules.',
                'use' => ['Website: open /trader?book=ai, or run it now with the button there (a few runs an hour, shared by everyone).', 'Bot: tap AI robot, or send /aitrader.'],
                'read' => ['The market view and each reason are checked number by number.', 'Vetoed means the buy rules said no. Thrown out means a number in its reasons could not be traced to a source.']],
            ['slug' => 'demo-account', 'label' => 'Practice account', 'emoji' => "\u{1F4BC}", 'cat' => 'Account', 'url' => '/account#demo', 'cmd' => 'account', 'classes' => ['Skills\Swap', 'Demo'],
                'does' => 'Practice trading with pretend SOL and USDC. Prices, Jupiter quotes and every safety check are real; the money is not. Nothing is signed or sent, so you cannot lose anything.',
                'use' => ['Website: open /account, start the practice account, then swap any pair. Add more pretend SOL or USDC whenever you like.', 'Bot: tap Practice account, then Start my practice account. Tap Buy or sell and send "1 SOL to BONK".'],
                'read' => ['Each trade gets its own report: the prices, the quote, a safety check of what you bought and the decision.', 'Profit or loss is what it is worth now against what you paid.'],
                'note' => 'The bot\'s practice account is separate from the website\'s.'],
            ['slug' => 'mainnet-wallet', 'label' => 'Your own wallet', 'emoji' => "\u{26A1}", 'cat' => 'Account', 'url' => '/account#mainnet', 'classes' => ['Skills\Swap', 'AccountApi'],
                'does' => 'Trade with your own wallet on Solana mainnet, with real money. Connect Phantom, Solflare or Backpack, or create or import a wallet in this browser.',
                'use' => ['Website: open /account, switch to Mainnet, connect or create a wallet, then check a trade, build it and sign it.', 'A wallet you create here is locked with your passcode. Back up its key before you put money in.'],
                'read' => ['The same checks as a practice trade run first. A trade that gets Do not buy is never built.', 'Your key never leaves your browser. The server only passes on a trade you already signed.']],
            ['slug' => 'autopilot', 'label' => 'Autopilot', 'emoji' => "\u{1F916}", 'cat' => 'Account', 'url' => '/account#demo', 'classes' => ['Skills\AiTrade', 'Demo'],
                'does' => 'A robot that trades your practice account for you, inside the limits you set: how much per buy, how many tokens at most, how much risk, and when to sell at a loss or a profit.',
                'use' => ['Website: on /account, set the limits, switch it on and save. Run it now to see a decision at once.', 'Bot: on the Practice account screen, tap Let a robot trade, then Robot: trade now to see a decision at once.'],
                'read' => ['The loss limit and the profit target are checked first, by rule. Then the AI decides, and every buy goes through Check before you buy.', 'It never buys High or Critical risk, and buys nothing while the market mood is risk-off.']],
            ['slug' => 'operator-agent', 'label' => 'Ask a question', 'emoji' => "\u{1F9E0}", 'cat' => 'Agents', 'url' => '/account#demo', 'cmd' => 'ask', 'mcp' => 'ask_proofhound', 'classes' => ['Skills\Ask'],
                'does' => 'Ask in your own words. It picks which Proofhound agents to run and answers from their reports. On your account page it can also look after your practice account: its balance, trades that go through Check before you buy, and alerts.',
                'use' => ['Website: open Chat (/chat) for a conversation with past chats on the left, ask on the home page, or use the ask box on your account page (/account).', 'Bot: tap Ask a question, or send /ask and your question.', 'In Chat it can read the wallet connected on the site once you tap Approve, and it prepares trades as cards that run only when you approve them. On the account page you can give it orders too, for example "swap 0.5 SOL to JUP if it is Low or Moderate risk".'],
                'read' => ['The answer names the agents it used. Every number in it is checked against the sources.', 'For data outside Proofhound\'s own agents (Bitcoin, Ethereum, the whole market, exchanges, NFTs) it can run a short query through CoinGecko\'s official MCP server; those numbers are recorded and checked like any other.', 'A trade it makes gets its own report, linked from the answer.', 'Each new chat starts with a fresh memory; a chat remembers its own last six turns.'],
                'ex' => ['Should I buy JUP or BONK with 1 SOL?']],
            ['slug' => 'wallet-xray', 'label' => 'Wallet scan', 'emoji' => "\u{1F45B}", 'cat' => 'Portfolio', 'url' => '/wallet', 'cmd' => 'xray', 'mcp' => 'xray_wallet', 'classes' => ['Skills\Wallet'],
                'does' => 'Scans any Solana wallet: what it holds and what it is worth. Then it checks for too much in one token, too little in stablecoins, positions too big to sell easily and risky tokens, and suggests a rebalance.',
                'use' => ['Website: open /wallet and connect your wallet or paste any address.', 'Bot: tap Scan a wallet and send an address, or send /xray and an address. On a token card, tap a top-holder percentage to scan that wallet.'],
                'read' => ['Each check passes, warns or fails. The default rules: at least 20% in stablecoins, at most 40% in one token, and no position bigger than 2% of the money in its trading pools.', 'The rebalance suggests trades that would fix the failed checks.', 'A Squads team wallet can turn the rebalance into a proposal for its members to approve.']],
            ['slug' => 'squads', 'label' => 'Team wallet (Squads)', 'emoji' => "\u{1F3DB}\u{FE0F}", 'cat' => 'Portfolio', 'url' => '/wallet', 'classes' => ['Squads'],
                'does' => 'Turns the suggested rebalance from a wallet scan into a real proposal in a Squads v4 team wallet (a multisig, where several members must approve), with your own approval in the same transaction.',
                'use' => ['Website: scan a Squads vault on /wallet, then send the rebalance to Squads.'],
                'read' => ['The other members approve or reject it in Squads. Nothing moves without them.']],
            ['slug' => 'pool-scout', 'label' => 'New tokens, checked', 'emoji' => "\u{1F195}", 'cat' => 'Market', 'url' => '/scout', 'kind' => 'scout', 'needs' => 'none', 'cmd' => 'scout', 'mcp' => 'scout_new_pools', 'every' => (int) env('SCOUT_INTERVAL_MIN', 20), 'classes' => ['Skills\Scout'],
                'does' => 'The newest Solana trading pools, checked on their own. Each new token is read on Solana and kept or dropped with a written reason. The kept ones also get a launch check: first buyers and creator.',
                'use' => ['Website: open /scout, or run it now from there.', 'Bot: tap Market today, then Brand-new tokens, or send /scout.'],
                'read' => ['Kept means it passed the basic safety screen. It does not mean it is a good buy.']],
            ['slug' => 'market-brief', 'label' => 'Today\'s summary', 'emoji' => "\u{1F9ED}", 'cat' => 'Market', 'kind' => 'brief', 'needs' => 'none', 'cmd' => 'brief', 'mcp' => 'solana_market_brief', 'every' => (int) env('BRIEF_INTERVAL_MIN', 360), 'classes' => ['Skills\Brief'],
                'does' => 'A summary of the Solana market: the biggest movers among large Solana coins, sector moves, trending pools checked on Solana, and Solana news.',
                'use' => ['Website: run it from the home page.', 'Bot: tap Market today, then Today\'s summary, or send /brief.'],
                'read' => ['Movers and sectors come first.', 'Trending pools show whether their creators can still print or freeze tokens.']],
            ['slug' => 'narrative-radar', 'label' => 'Hot themes', 'emoji' => "\u{1F525}", 'cat' => 'Market', 'kind' => 'narrative', 'needs' => 'none', 'cmd' => 'narratives', 'mcp' => 'narrative_radar', 'every' => (int) env('NARRATIVE_INTERVAL_MIN', 180), 'classes' => ['Skills\Narrative'],
                'does' => 'Themes that are getting popular on Solana, measured by the change in trading, plus CoinGecko sector moves and the leading tokens of the hottest themes.',
                'use' => ['Website: run it from the home page, or ask "which narratives are heating up?".', 'Bot: tap Market today, then Hot themes, or send /narratives.'],
                'read' => ['Themes are ranked by the change in trading volume, heating up or cooling down.', 'For the leading tokens it shows whether their creators can still print or freeze tokens.']],
            ['slug' => 'peg-check', 'label' => 'Stablecoin check', 'emoji' => "\u{2696}\u{FE0F}", 'cat' => 'Market', 'kind' => 'depeg', 'needs' => 'none', 'cmd' => 'peg', 'mcp' => 'peg_check', 'every' => (int) env('DEPEG_INTERVAL_MIN', 120), 'classes' => ['Skills\Depeg', 'Pyth'],
                'does' => 'Are stablecoins still worth one dollar? Stablecoins, and liquid staking tokens (staked SOL you can still trade), priced three ways: CoinGecko, Pyth read on Solana, and a real sale on Jupiter. Each is compared with one dollar, or with its stake pool rate.',
                'use' => ['Website: run it from the home page.', 'Bot: tap Market today, then Stablecoin check, or send /peg.'],
                'read' => ['Each coin passes, warns or fails by how far the worst of its three prices is from what it should be worth.']],
            ['slug' => 'news', 'label' => 'News that moves prices', 'emoji' => "\u{1F4F0}", 'cat' => 'Market', 'kind' => 'news', 'needs' => 'none', 'cmd' => 'news', 'mcp' => 'market_news', 'classes' => ['Skills\News'],
                'does' => 'The latest CoinGecko news matched to the coins that are trending or moving, or to the tokens in a wallet, with how far each coin moved since its headline.',
                'use' => ['Website: run it from the home page, or add a wallet address to match the news to its tokens.', 'Bot: tap Market today, then News, or send /news, or /news and a wallet address.'],
                'read' => ['Headlines are quoted as published. They are background, not proof.']],
            ['slug' => 'smart-money', 'label' => 'Smart money', 'emoji' => "\u{1F40B}", 'cat' => 'Market', 'url' => '/smart', 'cmd' => 'smart', 'mcp' => 'smart_money', 'every' => (int) env('SMART_INTERVAL_MIN', 60), 'classes' => ['Smart'],
                'does' => 'Wallets with a good record. Proofhound finds wallets that bought trending tokens, checks their past profits with CoinGecko wallet data, follows the good ones every hour and turns their new buys into signals.',
                'use' => ['Website: open /smart.', 'Bot: tap Market today, then What pro wallets buy, or send /smart.'],
                'read' => ['A signal is not a buy. Signals feed the rule robot, which still runs a full token check before any buy.']],
            ['slug' => 'market-pulse', 'label' => 'Prices now', 'emoji' => "\u{1F4CA}", 'cat' => 'Market', 'url' => '/#pulse', 'cmd' => 'pulse',
                'does' => 'A live view of the Solana market from CoinGecko: SOL, large coins, the whole crypto market, sectors and trending pools.',
                'use' => ['Website: scroll to the live prices on the home page.', 'Bot: tap Market today, then Prices now, or send /pulse.'],
                'read' => ['It refreshes on its own. Tap a token to check it.']],
            ['slug' => 'watchlist', 'label' => 'Token alerts', 'emoji' => "\u{1F440}", 'cat' => 'Alerts', 'url' => '/watch', 'cmd' => 'watch', 'every' => (int) env('WATCH_INTERVAL_MIN', 10), 'classes' => ['Watcher'],
                'does' => 'Get a message when a token\'s price moves, the money in its trading pools drops, or its creator can print or freeze tokens again. Each alert also runs Why it moved on its own.',
                'use' => ['Website: add a token on /watch, or write a rule like "BONK drops 10%". Link the website to Telegram to get the alerts there.', 'Bot: tap Alert me under a token card or open My alerts, or send /watch BONK drops 10%. Send /list to see your alerts.'],
                'read' => ['Each alert links to its report and to a one-tap sale.']],
            ['slug' => 'treasury-watch', 'label' => 'Wallet alerts', 'emoji' => "\u{1F3E6}", 'cat' => 'Alerts', 'url' => '/watch', 'every' => (int) env('WALLET_WATCH_INTERVAL_MIN', 60), 'classes' => ['Watcher'],
                'does' => 'Scans a wallet you follow again every hour and tells you when its risk rises, one of its checks starts failing or its value moves a lot.',
                'use' => ['Website: under a wallet scan, choose to watch this wallet.', 'Bot: under a wallet scan, tap Alert me about this wallet. My alerts lists the wallets you follow.'],
                'read' => ['Each alert names the check that changed.']],
            ['slug' => 'rug-alarm', 'label' => 'Rug alarm for your wallets', 'emoji' => "\u{1F6A8}", 'cat' => 'Alerts', 'url' => '/watch', 'every' => (int) env('WALLET_WATCH_INTERVAL_MIN', 60), 'classes' => ['RugAlarm', 'Skills\Liquidity'],
                'does' => 'For every wallet you follow, the five largest tokens it holds are checked every hour for money pulled out of their trading pools. When half or more of a pool\'s money left in a day, you get an alert with the Rug pull watch report and a one-tap sale.',
                'use' => ['Follow a wallet: under a wallet scan, choose to watch it (website), or tap Alert me about this wallet (bot). The rug alarm then runs on its own.'],
                'read' => ['The alert names the token, how much of its pool\'s money left and who took it out.', 'SOL, stablecoins and liquid staking tokens are skipped. Pools on DEXes CoinGecko does not record are not watched.']],
            ['slug' => 'copy-trade-guard', 'label' => 'Follow a wallet\'s buys', 'emoji' => "\u{1F46F}", 'cat' => 'Alerts', 'url' => '/watch', 'every' => (int) env('WATCH_INTERVAL_MIN', 10), 'classes' => ['CopyWatch', 'Skills\Guard'],
                'does' => 'Pick a wallet you might copy. Each time it buys a new token, Proofhound runs Check before you buy on that token and tells you what it bought and whether it looks OK to buy, needs care, or should not be bought.',
                'use' => ['Website: tap Follow its buys on a wallet scan, Wallet trades or Money trail report. The wallets you follow are listed on /watch.', 'Bot: tap Alert me when it buys under a wallet scan or a wallet report. My alerts lists them.'],
                'read' => ['Old trades never alert: following starts from the wallet\'s latest trade.', 'A Do not buy answer never comes with a buy link. You see a wallet\'s trades only after it makes them, so copying is always late.']],
            ['slug' => 'weekly-card', 'label' => 'Weekly wallet report card', 'emoji' => "\u{1F4C5}", 'cat' => 'Alerts', 'url' => '/watch', 'classes' => ['Watcher', 'Skills\Coach', 'Skills\Trail'],
                'does' => 'Once a week, for each wallet you follow with Telegram linked, one message: what it is worth now against last week, its largest holdings, what needs attention, and the money that came in and went out.',
                'use' => ['Follow a wallet and link Telegram (the bot\'s Alerts screen, or Link Telegram on the website\'s alerts page). The card arrives on its own every seven days.'],
                'read' => ['It is built from a Portfolio coach report and a Money trail report, both linked from the card.']],
            ['slug' => 'post-with-sources', 'label' => 'Post with its sources', 'emoji' => "\u{1F4E3}", 'cat' => 'Research', 'url' => '/?q=BONK', 'classes' => ['Post'],
                'does' => 'Turns a report into a post for X (at most 280 characters, or a short thread) in plain words, with the key figures and a link where every number shows its source. A post with a figure the verifier cannot trace is never offered.',
                'use' => ['Website: tap Write a post on a report, then Copy or Post on X.', 'Bot: tap Share as a post under a token card or a report.'],
                'read' => ['Every figure in the post comes from the report\'s evidence list.', 'Reports about one wallet and chat answers never get a post.']],
            ['slug' => 'group-guard', 'label' => 'Telegram group guard', 'emoji' => "\u{1F6E1}\u{FE0F}", 'cat' => 'Agents', 'url' => '/telegram', 'classes' => ['Telegram'],
                'does' => 'Add the bot to a Telegram group. Every token address or $TICKER someone posts gets a short reply: the risk level, what failed and the money in its pools, with a link to the full report.',
                'use' => ['Add @proofhoundbot to the group and make it an admin (or turn its privacy mode off in BotFather), so it can see the messages.', 'In the group: /check BONK, /guard off and /guard on (admins only), /help.'],
                'read' => ['At most two tokens per message and a limit per group, so the bot never floods the chat.', 'A report from the last fifteen minutes is reused instead of checking again.']],
            ['slug' => 'signed-price', 'label' => 'Signed prices for other agents', 'emoji' => "\u{270D}\u{FE0F}", 'cat' => 'For developers', 'url' => '/oracle', 'mcp' => 'signed_price', 'classes' => ['Oracle'],
                'does' => 'A CoinGecko price signed by the agent\'s Solana key, so another agent or a Solana program can prove where the price came from and when, and that nobody changed it.',
                'use' => ['GET /api/oracle?mint=<token address> or ?coin=<CoinGecko id or ticker>, or the MCP tool signed_price. POST /api/oracle/verify checks a statement.', 'Each answer includes a ready instruction for Solana\'s Ed25519 signature program, for checking it on chain.'],
                'read' => ['A statement is valid for five minutes. It holds the price, the CoinGecko endpoint it came from and the time it was read.']],
            ['slug' => 'track-record', 'label' => 'How the calls turned out', 'emoji' => "\u{1F3AF}", 'cat' => 'Trust', 'url' => '/track', 'cmd' => 'track', 'classes' => ['Outcomes', 'Calibrate'],
                'does' => 'Every call the agent made, priced again after one hour, one day and one week, so it is judged on what happened next: new tokens kept or dropped, buy checks, robot trades and risk levels. The weights of its rules adjust from these results.',
                'use' => ['Website: open /track.', 'Bot: tap Behind the scenes, then How my calls turned out, or send /track.'],
                'read' => ['Each group compares outcomes, for example the tokens the rule robot bought against the ones it skipped.']],
            ['slug' => 'benchmark', 'label' => 'Honesty test', 'emoji' => "\u{1F9EA}", 'cat' => 'Trust', 'url' => '/eval', 'cmd' => 'eval', 'classes' => ['Evals'],
                'does' => 'A daily test that tries to trick the agent into printing a number it cannot source: changed, wrongly cited, wrong-unit and made-up figures, plus trap questions for the AI.',
                'use' => ['Website: open /eval.', 'Bot: tap Behind the scenes, then Honesty test, or send /eval.'],
                'read' => ['Caught is how many bad figures it stopped. Kept is how many true ones it let through.', 'Known gaps, such as numbers written as words, are listed on purpose.']],
            ['slug' => 'receipts', 'label' => 'Receipts on Solana', 'emoji' => "\u{1F9FE}", 'cat' => 'Trust', 'url' => '/receipts', 'cmd' => 'verify', 'mcp' => 'verify_receipt', 'classes' => ['Anchor'],
                'does' => 'Each report\'s fingerprint is written to Solana in a small Memo transaction: its receipt. Anyone can check a report against it to see whether it was changed.',
                'use' => ['Website: open /receipts and paste a signature, or use the Solana link on a report.', 'Bot: tap More research, then Was a report changed?, or send /verify and a signature.'],
                'read' => ['A match proves the report was not changed after it was signed.']],
            ['slug' => 'attestations', 'label' => 'Verdict saved on Solana', 'emoji' => "\u{1F50F}", 'cat' => 'Trust', 'url' => '/t/BONK', 'cmd' => 'verdict', 'mcp' => 'read_attestation', 'classes' => ['Attest'],
                'does' => 'Each token check verdict is saved on Solana as a Solana Attestation Service record, once a day per token. Any program can read it.',
                'use' => ['Website: open a token\'s history page, for example /t/BONK.', 'Bot: tap More research, then Verdict saved on Solana, or send /verdict BONK.'],
                'read' => ['The record holds the risk level, the score, how many figures were traced and the report ID.']],
            ['slug' => 'agent-log', 'label' => 'What the agent did', 'emoji' => "\u{1F916}", 'cat' => 'Trust', 'url' => '/agent', 'cmd' => 'log',
                'does' => 'Every run and who started it: a person, the schedule, the alert loops, a Blink, the API, Telegram or another AI agent.',
                'use' => ['Website: open /agent.', 'Bot: tap Behind the scenes, then What I did, or send /log.'],
                'read' => ['Runs marked on its own were started by the schedule, not by a person.']],
            ['slug' => 'telegram', 'label' => 'Telegram bot', 'emoji' => "\u{1F4E8}", 'cat' => 'Agents', 'url' => '/telegram', 'classes' => ['Telegram'],
                'does' => 'Every feature in Telegram, in plain words, through buttons that update one message. Your alerts and the agents that run on their own post there too.',
                'use' => ['Open the bot from /telegram, then tap a button, or just send a ticker, a token address or a wallet address.', 'Send /words for crypto words explained, /skills for all agents and /guide for these guides.', 'On a token card, tap a first-buyer square to open that buyer, and tap a top-holder percentage to scan that wallet.'],
                'read' => ['A tap never adds a new message: the same one updates with live steps and then the answer.', 'The menu: Is this token safe?, Check before I buy, Scan a wallet, My alerts, Practice account, Market today, Rule robot, AI robot, More research, All agents, Ask a question, Behind the scenes, Words explained and How it works.']],
            ['slug' => 'mcp', 'label' => 'MCP server for AI agents', 'emoji' => "\u{1F50C}", 'cat' => 'For developers', 'url' => '/method#agents', 'cmd' => 'agents', 'classes' => ['Api'],
                'does' => 'Every Proofhound agent as a tool for Claude, Cursor or any other AI app that supports MCP. Each answer comes with its list of sources.',
                'use' => ['Add https://your-host/mcp as a streamable HTTP server, for example: claude mcp add --transport http proofhound https://your-host/mcp.', 'Bot: tap Behind the scenes, then For developers and AI agents, or send /agents.'],
                'read' => ['Each answer carries evidence tags such as [E4] and a list that maps every tag to its API call and the field it came from.']],
            ['slug' => 'x402', 'label' => 'Pay per report (x402)', 'emoji' => "\u{1F4B3}", 'cat' => 'For developers', 'url' => '/pay', 'classes' => ['Paywall'],
                'does' => 'Other AI agents can buy a report one request at a time. They get HTTP 402 with the price and a Solana Pay reference, the payment is checked on Solana, and then the report is sent.',
                'use' => ['Call the paid report endpoint, pay the amount it asks with the reference, then call again with the payment.'],
                'read' => ['The response header confirms which payment the report was delivered for.']],
            ['slug' => 'blinks', 'label' => 'Blinks (Solana Actions)', 'emoji' => "\u{26A1}", 'cat' => 'For developers', 'url' => '/guard', 'classes' => ['Api'],
                'does' => 'Check before you buy and Sell a token as Blinks: buttons that work in any app that shows Solana Actions. The check runs again on every request.',
                'use' => ['Share the buy or sell link where Blinks show up, or open it in a Blink app such as dial.to.'],
                'read' => ['A token that gets Do not buy never gets a trade built.', 'Be careful still builds the trade, and asks you to read the warnings before you sign.']],
        ];
    }

    private static $all = null;

    // Every entry, sorted A to Z by label.
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $out = [];
        foreach (self::builtins() as $b) {
            $b += ['kind' => null, 'needs' => null, 'url' => null, 'cmd' => null, 'mcp' => null, 'every' => null, 'classes' => [], 'ex' => [], 'note' => null, 'registry' => false, 'optional' => false, 'example' => ''];
            $b['classes'] = array_map(function ($c) {
                return 'Proofhound\\' . $c;
            }, $b['classes']);
            $out[$b['slug']] = $b;
        }
        foreach (Registry::all() as $k => $m) {
            if (!empty($m['hidden'])) {
                continue;
            }
            $g = isset(self::SKILL_GUIDES[$k]) ? self::SKILL_GUIDES[$k] : [];
            $out[$k] = [
                'slug' => $k, 'label' => $m['label'], 'emoji' => $m['emoji'], 'cat' => isset($g['cat']) ? $g['cat'] : 'Agents',
                'kind' => $k, 'needs' => $m['needs'], 'optional' => !empty($m['optional']), 'example' => (string) $m['example'], 'url' => null, 'cmd' => $m['cmd'], 'mcp' => $m['mcp'], 'every' => $m['every'],
                'classes' => [$m['class']], 'does' => $m['blurb'], 'plan' => $m['plan'],
                'use' => isset($g['use']) ? $g['use'] : self::autoUse($m),
                'read' => isset($g['read']) ? $g['read'] : ['The summary gives the answer first. Each check below passes, needs caution or fails, with the numbers behind it.', 'Click any number to see the CoinGecko call it came from.'],
                'note' => isset($g['note']) ? $g['note'] : null,
                'ex' => $m['example'] !== '' ? [$m['example']] : [],
                'registry' => true,
            ];
        }
        uasort($out, function ($a, $b) {
            return strcasecmp($a['label'], $b['label']);
        });
        return self::$all = $out;
    }

    private static function autoUse(array $m): array
    {
        $what = ['none' => 'Run it from the All agents page', 'token' => 'Name a token (ticker or token address)', 'coin' => 'Name a coin (ticker, CoinGecko id or token address)', 'wallet' => 'Paste a wallet address', 'query' => 'Describe what to look at'];
        return [$what[$m['needs']] . ($m['example'] !== '' ? ', for example ' . $m['example'] : '') . '.', 'Bot: /' . $m['cmd'] . '. MCP: ' . $m['mcp'] . '.'];
    }

    public static function get(string $slug)
    {
        $a = self::all();
        return isset($a[$slug]) ? $a[$slug] : null;
    }

    // The guide for a report kind, and for a page.
    public static function slugForKind(string $kind)
    {
        $map = ['token' => 'due-diligence', 'move' => 'why-it-moved', 'compare' => 'compare', 'guard' => 'swap-guard', 'wallet' => 'wallet-xray', 'scout' => 'pool-scout', 'brief' => 'market-brief', 'narrative' => 'narrative-radar', 'depeg' => 'peg-check', 'news' => 'news', 'backtest' => 'backtest', 'postmortem' => 'post-mortem', 'trade' => 'trading-agent', 'aitrade' => 'ai-trader', 'autopilot' => 'autopilot', 'ask' => 'operator-agent', 'smart' => 'smart-money', 'swap' => 'demo-account'];
        if (isset($map[$kind])) {
            return $map[$kind];
        }
        return self::get($kind) ? $kind : null;
    }

    public static function slugForPage(string $page)
    {
        $map = ['trader' => 'trading-agent', 'guard' => 'swap-guard', 'exit' => 'exit', 'orders' => 'orders', 'scout' => 'pool-scout', 'watch' => 'watchlist', 'wallet' => 'wallet-xray', 'smart' => 'smart-money', 'track' => 'track-record', 'eval' => 'benchmark', 'receipts' => 'receipts', 'pay' => 'x402', 'account' => 'demo-account', 'agent' => 'agent-log', 'dossier' => 'dossier'];
        return isset($map[$page]) ? $map[$page] : null;
    }

    // ---------- Data sources, read from the code ----------

    public static function sources(array $classes): array
    {
        $paths = [];
        $other = [];
        foreach ($classes as $cls) {
            try {
                if (!class_exists($cls)) {
                    continue;
                }
                $src = (string) file_get_contents((new \ReflectionClass($cls))->getFileName());
            } catch (\Throwable $e) {
                continue;
            }
            if (preg_match_all("/'path'\\s*=>\\s*/", $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as $hit) {
                    $p = self::pathFrom(self::exprAt($src, $hit[1] + strlen($hit[0])));
                    if ($p) {
                        $paths[$p] = true;
                    }
                }
            }
            if (preg_match_all('/CoinGecko::(s[A-Z]\w*)\(/', $src, $m)) {
                foreach (array_unique($m[1]) as $fn) {
                    $p = self::specPath($fn);
                    if ($p) {
                        $paths[$p] = true;
                    }
                }
            }
            if (preg_match('/->jup->|Jupiter::/', $src)) {
                $other['Jupiter quotes and swaps'] = true;
            }
            if (preg_match('/->sol->|new Solana\(|->rpc\(|Solana::analyzeMint/', $src)) {
                $other['Solana, read straight from the blockchain (RPC)'] = true;
            }
            if (preg_match('/Llm::chat/', $src)) {
                $other['An AI (a language model), with every number it writes checked against the sources'] = true;
            }
            if (preg_match('/Pyth::/', $src)) {
                $other['Pyth price accounts on Solana'] = true;
            }
            if (preg_match('/Token::collect/', $src)) {
                $other['The Proofhound token check'] = true;
            }
            if (preg_match('/Anchor::send|memoTx/', $src)) {
                $other['Solana Memo transactions'] = true;
            }
        }
        $p = [];
        foreach (array_keys($paths) as $x) {
            $p[preg_replace('/\{\w+\},\{\w+\}/', '{mints}', rawurldecode($x))] = true;
        }
        $p = array_keys($p);
        sort($p);
        return ['coingecko' => $p, 'other' => array_keys($other)];
    }

    // The PHP expression that starts at $pos, up to the first top-level comma or closing bracket.
    private static function exprAt(string $src, int $pos): string
    {
        $depth = 0;
        $out = '';
        $n = strlen($src);
        for ($i = $pos; $i < $n && $i < $pos + 400; $i++) {
            $c = $src[$i];
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $n && $src[$j] !== $c) {
                    $j += $src[$j] === '\\' ? 2 : 1;
                }
                $out .= substr($src, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                break;
            }
            $out .= $c;
        }
        return trim($out);
    }

    // '/coins/' . rawurlencode($cid) . '/tickers' -> /coins/{cid}/tickers
    private static function pathFrom(string $expr)
    {
        if ($expr === '' || ($expr[0] !== "'" && $expr[0] !== '"')) {
            return null;
        }
        $parts = preg_split('/(\'[^\']*\'|"[^"]*")/', $expr, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $path = '';
        foreach ($parts as $t) {
            if ($t[0] === "'" || $t[0] === '"') {
                $path .= substr($t, 1, -1);
            } else {
                $t = trim($t, " .\t\n");
                if ($t === '') {
                    continue;
                }
                $path .= preg_match_all('/\$(\w+)/', $t, $vm) ? '{' . end($vm[1]) . '}' : '{x}';
            }
        }
        $path = preg_replace('/\?.*$/', '', $path);
        return strpos($path, '/') === 0 && strlen($path) > 2 ? $path : null;
    }

    // The path a CoinGecko::s*() helper builds, with placeholders for its arguments.
    private static function specPath(string $fn)
    {
        try {
            $rm = new \ReflectionMethod(CoinGecko::class, $fn);
            $args = [];
            foreach ($rm->getParameters() as $p) {
                $t = $p->getType() ? (string) $p->getType() : '';
                if ($t === 'array') {
                    $args[] = ['{' . $p->getName() . '}'];
                } elseif ($t === 'int' || $t === 'float') {
                    $args[] = 1;
                } elseif ($t === 'bool') {
                    $args[] = true;
                } elseif ($p->isOptional() && $t !== 'string') {
                    $args[] = $p->getDefaultValue();
                } else {
                    $args[] = '{' . $p->getName() . '}';
                }
            }
            $spec = $rm->invokeArgs(null, $args);
            return is_array($spec) && isset($spec['path']) ? (string) $spec['path'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
