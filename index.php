<?php
/**
 * index.php — Habit Tracker (Fixed & Improved)
 * ==============================================
 * Handles all CRUD, toggle, streaks, mood, history via PHP + XML only.
 *
 * BUG FIXED: findHabitById() was returning a SimpleXML key (string like "0")
 *            instead of a true PHP integer. Fixed with explicit (int) cast.
 *
 * NEW FEATURES ADDED:
 *   - "Mark All as Done"     → marks every habit completed for today
 *   - "Mark All as Not Done" → un-marks every habit (keeps streaks intact)
 */

// ═══════════════════════════════════════════════
// SECTION 1: SETUP & HELPER FUNCTIONS
// ═══════════════════════════════════════════════

$dataFile = __DIR__ . '/data.xml';
$today    = date('Y-m-d');

// ── loadXML ──────────────────────────────────────────────────────
// Reads data.xml and returns a SimpleXMLElement object.
// SimpleXML automatically maps each XML tag to an object property.
// Example: $xml->habits->habit[0]->n  gives the first habit's name.
function loadXML(): SimpleXMLElement {
    global $dataFile;
    return simplexml_load_file($dataFile);
}

// ── saveXML ──────────────────────────────────────────────────────
// Saves the modified SimpleXMLElement back to data.xml.
// We use DOMDocument so the file is saved with neat indentation.
function saveXML(SimpleXMLElement $xml): void {
    global $dataFile;
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput       = true;
    $dom->loadXML($xml->asXML());
    $dom->save($dataFile);
}

// ── generateId ───────────────────────────────────────────────────
// Creates a unique numeric ID for a new habit by finding the
// current highest ID and adding 1.
function generateId(SimpleXMLElement $xml): int {
    $maxId = 0;
    foreach ($xml->habits->habit as $h) {
        $id = (int)$h['id'];
        if ($id > $maxId) $maxId = $id;
    }
    return $maxId + 1;
}

// ── findHabitById ────────────────────────────────────────────────
// Returns the NUMERIC ARRAY INDEX of a habit matched by its id="" attribute.
// Returns -1 if no match is found.
//
// ★ ROOT CAUSE OF THE BUG (was on line 67 in original):
//   When you do:
//       foreach ($xml->habits->habit as $i => $h)
//   SimpleXML gives $i as a STRING (e.g. "0", "1", "2") — NOT a PHP integer.
//   The return type was declared as ": int", so PHP 8 threw a fatal
//   TypeError because it detected a string being returned.
//
// ★ THE FIX:
//   Cast $i to (int) before returning it: return (int)$i;
//   This forces the string "0" → integer 0, satisfying the : int return type.
function findHabitById(SimpleXMLElement $xml, int $targetId): int {
    $index = 0;
    foreach ($xml->habits->habit as $h) {
        if ((int)$h['id'] === $targetId) {
            return $index;
        }
        $index++;
    }
    return -1; // not found
}

// ═══════════════════════════════════════════════
// SECTION 2: STREAK HELPER
// ═══════════════════════════════════════════════

/**
 * applyStreakAndMark() — Centralised streak logic for marking a habit done.
 * Called by both "toggle" (single) and "mark_all" (bulk) actions.
 *
 * STREAK RULES:
 *   1. If the habit was last completed YESTERDAY → consecutive day → streak + 1
 *   2. If the habit was last completed TODAY already → already marked (no change)
 *   3. Any other case (first time, or missed a day) → streak resets to 1
 *
 * We pass the habit node by reference so SimpleXML updates it in place.
 */
function applyStreakAndMark(SimpleXMLElement $habit, string $today): void {
    $lastDate  = (string)$habit->last_completed;
    $yesterday = date('Y-m-d', strtotime('-1 day'));

    if ($lastDate === $today) {
        // Already marked today — nothing to do (avoid double-counting streak)
        // But we MUST flip completed to 'yes' in case it was un-toggled earlier today
        $habit->completed = 'yes';
        return;
    }

    if ($lastDate === $yesterday) {
        // Completed yesterday AND today → consecutive streak
        $habit->streak = (int)$habit->streak + 1;
    } else {
        // Either first time ever, or a day was missed → start fresh
        $habit->streak = 1;
    }

    $habit->completed      = 'yes';
    $habit->last_completed = $today;
}

// ═══════════════════════════════════════════════
// SECTION 3: HANDLE ALL POST ACTIONS
// ═══════════════════════════════════════════════

$message = ''; // feedback message shown to the user after a redirect

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $xml    = loadXML();

    // ────────────────────────────────────────────
    // CREATE: Add a new habit
    // Inserts a new <habit> node into $xml->habits
    // ────────────────────────────────────────────
    if ($action === 'add') {
        $name = trim(htmlspecialchars($_POST['name'] ?? ''));
        $difficulty = in_array($_POST['difficulty'] ?? '', ['Easy', 'Medium', 'Hard'])
                        ? $_POST['difficulty'] : 'Easy';

        if ($name !== '') {
            $newId    = generateId($xml);
            $newHabit = $xml->habits->addChild('habit');
            $newHabit->addAttribute('id', $newId);
            $newHabit->addChild('name', $name);              // <name> stores the habit name
            $newHabit->addChild('difficulty', $difficulty);
            $newHabit->addChild('streak', 0);
            $newHabit->addChild('completed', 'no');
            $newHabit->addChild('last_completed', '');    // empty = never done
            saveXML($xml);
            $message = "✅ Habit \"$name\" added!";
        } else {
            $message = "⚠️ Please enter a habit name.";
        }
    }

    // ────────────────────────────────────────────
    // UPDATE: Edit an existing habit's name/difficulty
    // Finds the habit by ID, then updates its fields directly
    // ────────────────────────────────────────────
    elseif ($action === 'edit') {
        $id         = (int)($_POST['id'] ?? 0);
        $name       = trim(htmlspecialchars($_POST['name'] ?? ''));
        $difficulty = in_array($_POST['difficulty'] ?? '', ['Easy', 'Medium', 'Hard'])
                        ? $_POST['difficulty'] : 'Easy';
        $idx = findHabitById($xml, $id);

        if ($idx >= 0 && $name !== '') {
            // SimpleXML lets you assign directly to a property to update it
            $xml->habits->habit[$idx]->name          = $name;
            $xml->habits->habit[$idx]->difficulty = $difficulty;
            saveXML($xml);
            $message = "✏️ Habit updated!";
        } else {
            $message = "⚠️ Could not update — habit not found or name is empty.";
        }
    }

    // ────────────────────────────────────────────
    // DELETE: Remove a habit permanently
    // unset() on a SimpleXML node removes it from the XML tree
    // ────────────────────────────────────────────
    elseif ($action === 'delete') {
        $id  = (int)($_POST['id'] ?? 0);
        $idx = findHabitById($xml, $id);

        if ($idx >= 0) {
            $name = (string)$xml->habits->habit[$idx]->name;
            unset($xml->habits->habit[$idx]);
            saveXML($xml);
            $message = "🗑️ Habit \"$name\" deleted.";
        } else {
            $message = "⚠️ Habit not found.";
        }
    }

    // ────────────────────────────────────────────
    // TOGGLE: Mark one habit done ↔ not done
    // Uses applyStreakAndMark() when marking done.
    // When un-marking, streak is kept (benefit of doubt).
    // ────────────────────────────────────────────
    elseif ($action === 'toggle') {
        $id  = (int)($_POST['id'] ?? 0);
        $idx = findHabitById($xml, $id);     // ← now always returns int, no crash

        if ($idx >= 0) {
            $habit   = $xml->habits->habit[$idx];
            $current = (string)$habit->completed;

            if ($current === 'yes') {
                // Un-mark: just flip to 'no', leave streak untouched
                $habit->completed = 'no';
            } else {
                // Mark done + apply streak logic
                applyStreakAndMark($habit, $today);
            }

            saveXML($xml);
        }

        // PRG pattern: redirect after POST so F5 doesn't re-submit the form
        header("Location: index.php");
        exit;
    }

    // ────────────────────────────────────────────
    // MARK ALL DONE: Marks every habit completed for today
    // NEW FEATURE — loops through all habits and applies streak logic to each
    // ────────────────────────────────────────────
    elseif ($action === 'mark_all_done') {
        $count = 0;
        foreach ($xml->habits->habit as $habit) {
            if ((string)$habit->completed !== 'yes') {
                applyStreakAndMark($habit, $today);  // streak-safe mark
                $count++;
            }
        }
        saveXML($xml);
        $message = $count > 0
            ? "✅ Marked $count habit(s) as done!"
            : "ℹ️ All habits were already marked done.";
    }

    // ────────────────────────────────────────────
    // MARK ALL NOT DONE: Un-marks every habit for today
    // NEW FEATURE — resets completed to 'no', keeps streaks intact
    // ────────────────────────────────────────────
    elseif ($action === 'mark_all_not_done') {
        foreach ($xml->habits->habit as $habit) {
            $habit->completed = 'no';
            // Note: we do NOT touch streak or last_completed here.
            // The streak will naturally reset on the next day if the
            // habit isn't completed before midnight.
        }
        saveXML($xml);
        $message = "↩️ All habits marked as not done.";
    }

    // ────────────────────────────────────────────
    // SET MOOD: Store today's mood emoji in XML
    // ────────────────────────────────────────────
    elseif ($action === 'set_mood') {
        $mood = htmlspecialchars($_POST['mood'] ?? '');
        $xml->daily->date = $today;
        $xml->daily->mood = $mood;
        saveXML($xml);
        $message = "😊 Mood saved!";
    }

    // ────────────────────────────────────────────
    // RESET DAY: Snapshot today's progress → history, then clear completion
    // 1. Count completed habits for today
    // 2. Append an <entry> to <history> (keep max 3)
    // 3. Reset all habits to completed=no
    // 4. Clear the daily mood
    // ────────────────────────────────────────────
    elseif ($action === 'reset_day') {
        // Step 1: count today's progress
        $total     = count($xml->habits->habit);
        $completed = 0;
        foreach ($xml->habits->habit as $h) {
            if ((string)$h->completed === 'yes') $completed++;
        }

        // Step 2: append to history
        $entry = $xml->history->addChild('entry');
        $entry->addChild('date', $today);
        $entry->addChild('completed', $completed);
        $entry->addChild('total', $total);

        // Step 2b: trim history to only the latest 3 entries
        $entryCount = count($xml->history->entry);
        while ($entryCount > 3) {
            unset($xml->history->entry[0]);  // remove the oldest
            $entryCount--;
        }

        // Step 3: reset all habits' completion status for the new day
        foreach ($xml->habits->habit as $h) {
            $h->completed = 'no';
        }

        // Step 4: clear mood
        $xml->daily->date = '';
        $xml->daily->mood = '';

        saveXML($xml);
        $message = "🔄 Day reset! Yesterday's summary saved to history.";
    }

    // Redirect after every POST except toggle (which redirects itself above)
    if ($action !== 'toggle') {
        header("Location: index.php?msg=" . urlencode($message));
        exit;
    }
}

// ═══════════════════════════════════════════════
// SECTION 4: LOAD DATA FOR DISPLAY (READ)
// ═══════════════════════════════════════════════

$xml    = loadXML();
$habits = $xml->habits->habit;

// Pick up flash message passed via ?msg= query parameter
if (isset($_GET['msg'])) {
    $message = htmlspecialchars($_GET['msg']);
}

// ── Progress stats ────────────────────────────
$total     = count($habits);
$completed = 0;
$easyDone  = $medDone = $hardDone = 0;

foreach ($habits as $h) {
    if ((string)$h->completed === 'yes') {
        $completed++;
        $diff = (string)$h->difficulty;
        if ($diff === 'Easy')        $easyDone++;
        elseif ($diff === 'Medium')  $medDone++;
        elseif ($diff === 'Hard')    $hardDone++;
    }
}

$pct = ($total > 0) ? round(($completed / $total) * 100) : 0;

// ── Motivational message (based on %) ────────
if ($pct >= 80) {
    $motivMsg   = "Amazing consistency! 🔥";
    $motivClass = "high";
} elseif ($pct >= 40) {
    $motivMsg   = "Good job, keep going 💪";
    $motivClass = "mid";
} else {
    $motivMsg   = "Start small, don't quit 🌱";
    $motivClass = "low";
}

// ── Mood ─────────────────────────────────────
$todayDate = (string)$xml->daily->date;
$todayMood = ($todayDate === $today) ? (string)$xml->daily->mood : '';

$moodMessages = [
    '😊' => "You're glowing today — ride that energy!",
    '😄' => "Excitement is rocket fuel. Use it!",
    '😌' => "Calm is powerful. Stay grounded.",
    '😐' => "Neutral days are still progress days.",
    '😴' => "Tired is okay — even one habit counts.",
    '😞' => "Rough day? You showed up. That's enough.",
    '😣' => "Breathe. One step at a time.",
    ''   => '',
];
$moodMsg = $moodMessages[$todayMood] ?? '';

// ── Habit of the Day ─────────────────────────
$suggestions = (array)$xml->suggestions->suggestion;
$habitOfDay  = $suggestions[array_rand($suggestions)];

// ── History (most recent first) ──────────────
$history = [];
foreach ($xml->history->entry as $e) {
    $history[] = [
        'date'      => (string)$e->date,
        'completed' => (int)$e->completed,
        'total'     => (int)$e->total,
    ];
}
$history = array_reverse($history); // newest first

// ── Edit pre-fill ─────────────────────────────
$editId   = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$editData = null;
if ($editId) {
    $idx = findHabitById($xml, $editId);
    if ($idx >= 0) {
        $h = $xml->habits->habit[$idx];
        $editData = [
            'id'         => $editId,
            'name'       => (string)$h->name,
            'difficulty' => (string)$h->difficulty,
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Habit Tracker</title>
    <!-- Simplified styling -->
    <link rel="stylesheet" href="style.css">
</head>
<body>

<div class="container">
    <header>
        <h1>Habit Tracker</h1>
        <p>Date: <?= date('l, d M Y') ?></p>
    </header>

    <main>
        <!-- Feedback message -->
        <?php if ($message): ?>
        <div class="message"><?= $message ?></div>
        <?php endif; ?>

        <!-- Progress Summary -->
        <div class="section">
            <h2>Today's Progress</h2>
            <p>You have completed <b><?= $completed ?></b> out of <b><?= $total ?></b> habits (<?= $pct ?>%).</p>
            <p><em><?= $motivMsg ?></em></p>
            <form method="POST" class="inline" onsubmit="return confirm('Save today\'s progress to history and reset all habits?')">
                <input type="hidden" name="action" value="reset_day">
                <button class="btn-secondary">Reset Day</button>
            </form>
        </div>

        <!-- Add / Edit Habit Form -->
        <div class="section">
            <h2><?= $editData ? 'Edit Habit' : 'Add New Habit' ?></h2>
            <form method="POST">
                <input type="hidden" name="action" value="<?= $editData ? 'edit' : 'add' ?>">
                <?php if ($editData): ?>
                <input type="hidden" name="id" value="<?= $editData['id'] ?>">
                <?php endif; ?>
                
                <label>Name:</label>
                <input type="text" name="name" placeholder="Habit name" value="<?= $editData ? htmlspecialchars($editData['name']) : '' ?>" required>
                
                <label>Difficulty:</label>
                <select name="difficulty">
                    <?php foreach (['Easy', 'Medium', 'Hard'] as $d): ?>
                    <option value="<?= $d ?>" <?= ($editData && $editData['difficulty'] === $d) ? 'selected' : '' ?>><?= $d ?></option>
                    <?php endforeach; ?>
                </select>
                
                <button type="submit"><?= $editData ? 'Save' : 'Add Habit' ?></button>
                <?php if ($editData): ?>
                <a href="index.php">Cancel</a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Habit List -->
        <div class="section">
            <h2>Your Habits</h2>
            
            <?php if ($total > 0): ?>
            <div>
                <form method="POST" class="inline">
                    <input type="hidden" name="action" value="mark_all_done">
                    <button class="btn-small">Mark All Done</button>
                </form>
                <form method="POST" class="inline">
                    <input type="hidden" name="action" value="mark_all_not_done">
                    <button class="btn-small btn-secondary">Unmark All</button>
                </form>
            </div>
            <?php endif; ?>

            <div class="habit-list">
            <?php if ($total === 0): ?>
                <p>No habits yet. Add one above.</p>
            <?php else: ?>
                <?php foreach ($habits as $h):
                    $hId     = (int)$h['id'];
                    $hName   = (string)$h->name;
                    $hDiff   = (string)$h->difficulty;
                    $hDone   = ((string)$h->completed === 'yes');
                    $hStreak = (int)$h->streak;
                ?>
                <div class="habit-box <?= $hDone ? 'completed' : '' ?>">
                    <div class="habit-main">
                        <form method="POST" class="inline">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= $hId ?>">
                            <button type="submit" class="<?= $hDone ? 'btn-secondary' : '' ?>">
                                <?= $hDone ? 'Undo' : 'Done' ?>
                            </button>
                        </form>
                        <div class="habit-info">
                            <div class="habit-name <?= $hDone ? 'struck' : '' ?>"><?= htmlspecialchars($hName) ?></div>
                            <div class="habit-meta">
                                Difficulty: <span class="badge diff-<?= strtolower($hDiff) ?>"><?= $hDiff ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="habit-right">
                        <div class="habit-streak">🔥 <?= $hStreak ?> day<?= $hStreak !== 1 ? 's' : '' ?></div>
                        <div class="habit-actions">
                            <a href="?edit=<?= $hId ?>">Edit</a> | 
                            <form method="POST" class="inline" onsubmit="return confirm('Delete this habit?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $hId ?>">
                                <button class="btn-small btn-secondary">Delete</button>
                            </form>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
            </div>
        </div>

        <!-- Mood Section -->
        <div class="section">
            <h2>Mood Track</h2>
            <?php if ($todayMood): ?>
                <p>Today's mood: <?= $todayMood ?> - <?= $moodMsg ?></p>
                <form method="POST" class="inline">
                    <input type="hidden" name="action" value="set_mood">
                    <input type="hidden" name="mood" value="">
                    <button class="btn-small btn-secondary">Change mood</button>
                </form>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="action" value="set_mood">
                    <label>How are you feeling today?</label><br><br>
                    <?php foreach (['😊','😄','😌','😐','😴','😞','😣'] as $m): ?>
                        <button type="submit" name="mood" value="<?= $m ?>"><?= $m ?></button>
                    <?php endforeach; ?>
                </form>
            <?php endif; ?>
        </div>

        <!-- History & Habit of the Day -->
        <div class="section">
            <h2>Extra Info</h2>
            <p><strong>Habit of the Day:</strong> <?= htmlspecialchars($habitOfDay) ?></p>

            <?php if (!empty($history)): ?>
                <h3>Recent History</h3>
                <ul>
                    <?php foreach ($history as $entry): ?>
                        <li><?= $entry['date'] ?>: <?= $entry['completed'] ?>/<?= $entry['total'] ?> habits completed</li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

    </main>

    <hr>
    <footer>
        <p><small>Habit Tracker · Beginner Project · <?= date('Y') ?></small></p>
    </footer>
</div>

</body>
</html>
