
<?php

include "config.php";

// Find investments that have reached their end date.
$investments = mysqli_query(
    $conn,
    "SELECT id
     FROM user_investments
     WHERE status = 'Active'
       AND end_date <= NOW()"
);

if (!$investments) {
    error_log("Investment lookup failed: " . mysqli_error($conn));
    exit("Unable to retrieve investments.");
}

while ($row = mysqli_fetch_assoc($investments)) {

    $investment_id = (int) $row['id'];

    // Start a database transaction.
    mysqli_begin_transaction($conn);

    try {

        // Lock this investment so concurrent completion attempts
        // cannot process it at the same time.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT user_id, amount, expected_profit
             FROM user_investments
             WHERE id = ?
               AND status = 'Active'
               AND end_date <= NOW()
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param($stmt, "i", $investment_id);

        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }

        $result = mysqli_stmt_get_result($stmt);
        $investment = mysqli_fetch_assoc($result);

        mysqli_stmt_close($stmt);

        // Another process may already have completed this investment.
        if (!$investment) {
            mysqli_commit($conn);
            continue;
        }

        $user_id = (int) $investment['user_id'];
        $amount = (float) $investment['amount'];
        $profit = (float) $investment['expected_profit'];

        $total_return = $amount + $profit;

        // Mark the investment as completed first.
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE user_investments
             SET status = 'Completed',
                 profit_earned = expected_profit
             WHERE id = ?
               AND status = 'Active'"
        );

        if (!$stmt) {
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param($stmt, "i", $investment_id);

        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }

        if (mysqli_stmt_affected_rows($stmt) !== 1) {
            mysqli_stmt_close($stmt);
            throw new Exception("Investment could not be marked completed.");
        }

        mysqli_stmt_close($stmt);

        // Return the principal and profit to the user's wallet.
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE users
             SET balance = balance + ?,
                 total_profit = total_profit + ?
             WHERE id = ?"
        );

        if (!$stmt) {
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param(
            $stmt,
            "ddi",
            $total_return,
            $profit,
            $user_id
        );

        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception(mysqli_stmt_error($stmt));
        }

        if (mysqli_stmt_affected_rows($stmt) !== 1) {
            mysqli_stmt_close($stmt);
            throw new Exception("User wallet could not be updated.");
        }

        mysqli_stmt_close($stmt);

        // Save both changes together.
        mysqli_commit($conn);

    } catch (Throwable $e) {

        // Undo both changes if anything fails.
        mysqli_rollback($conn);

        error_log(
            "Investment completion failed for investment ID "
            . $investment_id . ": " . $e->getMessage()
        );
    }
}

echo "Investment completion check finished.";

?>

