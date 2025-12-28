<?php
/**
 * Telegram Earning Bot - Optimized for Render.com Docker Deployment
 */

// Prevent script timeout for long polling
set_time_limit(0);
ini_set('max_execution_time', 0);

// Bot configuration
// Note: It is safer to use environment variables like getenv('BOT_TOKEN')
define('BOT_TOKEN', 'Place_Your_Token_Here');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', __DIR__ . '/users.json');
define('ERROR_LOG', __DIR__ . '/error.log');

// Error logging
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$timestamp] $message\n", FILE_APPEND);
}

// Data management
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            file_put_contents(USERS_FILE, json_encode([]));
            chmod(USERS_FILE, 0666);
        }
        $data = file_get_contents(USERS_FILE);
        return json_decode($data, true) ?: [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

function saveUsers($users) {
    try {
        file_put_contents(USERS_FILE, json_encode($users, JSON_PRETTY_PRINT));
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        return false;
    }
}

// Message sending with inline keyboard
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage?' . http_build_query($params);
        return file_get_contents($url);
    } catch (Exception $e) {
        logError("Send message failed: " . $e->getMessage());
        return false;
    }
}

// Main keyboard
function getMainKeyboard() {
    return [
        [['text' => '💰 Earn', 'callback_data' => 'earn'], ['text' => '💳 Balance', 'callback_data' => 'balance']],
        [['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'], ['text' => '👥 Referrals', 'callback_data' => 'referrals']],
        [['text' => '📤 Withdraw', 'callback_data' => 'withdraw'], ['text' => '❓ Help', 'callback_data' => 'help']]
    ];
}

// Process commands and callbacks
function processUpdate($update) {
    $users = loadUsers();
    
    if (isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        $text = trim($update['message']['text'] ?? '');
        
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        if (strpos($text, '/start') === 0) {
            $parts = explode(' ', $text);
            $ref = $parts[1] ?? null;
            
            if ($ref && !$users[$chat_id]['referred_by']) {
                foreach ($users as $id => $user) {
                    if ($user['ref_code'] === $ref && $id != $chat_id) {
                        $users[$chat_id]['referred_by'] = $id;
                        $users[$id]['referrals']++;
                        $users[$id]['balance'] += 50; 
                        sendMessage($id, "🎉 New referral! +50 points bonus!");
                        break;
                    }
                }
            }
            
            $msg = "Welcome to Earning Bot!\nEarn points, invite friends, and withdraw your earnings!\n\nYour referral code: <b>{$users[$chat_id]['ref_code']}</b>";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } elseif (isset($update['callback_query'])) {
        $chat_id = $update['callback_query']['message']['chat']['id'];
        $data = $update['callback_query']['data'];
        
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = ['balance' => 0, 'last_earn' => 0, 'referrals' => 0, 'ref_code' => substr(md5($chat_id . time()), 0, 8), 'referred_by' => null];
        }
        
        $msg = "";
        switch ($data) {
            case 'earn':
                $time_diff = time() - $users[$chat_id]['last_earn'];
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] += $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $msg = "✅ You earned $earn points!\nNew balance: {$users[$chat_id]['balance']}";
                }
                break;
                
            case 'balance':
                $msg = "💰 <b>Your Balance</b>\nPoints: {$users[$chat_id]['balance']}\nReferrals: {$users[$chat_id]['referrals']}";
                break;
                
            case 'leaderboard':
                $balances = array_column($users, 'balance');
                array_multisort($balances, SORT_DESC, $users);
                $top = array_slice($users, 0, 5, true);
                $msg = "🏆 <b>Top Earners</b>\n";
                $i = 1;
                foreach ($top as $id => $u) {
                    $msg .= "$i. User $id: {$u['balance']} points\n";
                    $i++;
                }
                break;
                
            case 'referrals':
                $bot_username = "YOUR_BOT_USERNAME"; // Replace with your bot username
                $link = "https://t.me/$bot_username?start={$users[$chat_id]['ref_code']}";
                $msg = "👥 <b>Referral System</b>\nYour code: <code>{$users[$chat_id]['ref_code']}</code>\nReferrals: {$users[$chat_id]['referrals']}\n\nLink: $link\n\n🎁 50 points per referral!";
                break;
                
            case 'withdraw':
                $min = 100;
                if ($users[$chat_id]['balance'] < $min) {
                    $msg = "📤 <b>Withdrawal</b>\nMinimum: $min points\nYour balance: {$users[$chat_id]['balance']}\nNeed " . ($min - $users[$chat_id]['balance']) . " more points!";
                } else {
                    $amount = $users[$chat_id]['balance'];
                    $users[$chat_id]['balance'] = 0;
                    $msg = "✅ Withdrawal of $amount points requested!\nOur team will process it soon.";
                }
                break;
                
            case 'help':
                $msg = "ℹ️ <b>Help</b>\n🔹 Earn: Get 10 points/min\n🔹 Refer: 50 points/ref\n🔹 Withdraw: Min 100 points\nUse buttons below to navigate!";
                break;
        }
        sendMessage($chat_id, $msg, getMainKeyboard());
    }
    
    saveUsers($users);
}

// Function to handle long polling
function runBot() {
    // Clear Webhook before starting polling
    file_get_contents(API_URL . 'setWebhook?url=');
    
    echo "Bot is starting...\n";
    $offset = 0;

    while (true) {
        try {
            $url = API_URL . "getUpdates?offset=$offset&timeout=20";
            $response = file_get_contents($url);
            $updates = json_decode($response, true);
            
            if ($updates['ok'] && !empty($updates['result'])) {
                foreach ($updates['result'] as $update) {
                    $offset = $update['update_id'] + 1;
                    processUpdate($update);
                }
            }
        } catch (Exception $e) {
            logError("Polling error: " . $e->getMessage());
            sleep(2);
        }
        usleep(500000); // 0.5 second delay to save CPU
    }
}

// Start bot if accessed via Command Line or if triggered
// On Render, we trigger this via the Docker CMD
if (php_sapi_name() === 'cli' || isset($_GET['run'])) {
    runBot();
} else {
    echo "<h1>Bot Status: Active</h1>";
    echo "<p>The bot is running in polling mode. Check your Telegram!</p>";
    // Optionally trigger runBot here if Docker CMD doesn't use CLI
    runBot(); 
}