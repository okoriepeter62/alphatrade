<?php

function updateUserProfit($conn, $user_id) {

    $user_id = (int) $user_id;

    if ($user_id <= 0) {
        return false;
    }

    mysqli_begin_transaction($conn);

    try {

        // Fetch and lock all active investments.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT *
             FROM user_investments
             WHERE user_id = ?
             AND status = 'Active'
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new Exception("Unable to prepare investment query.");
        }

        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);

        $investments = [];

        while ($row = mysqli_fetch_assoc($result)) {
            $investments[] = $row;
        }

        mysqli_stmt_close($stmt);

        $now = time();

        foreach ($investments as $investment) {

            $investment_id = (int) $investment['id'];

            $amount = (float) $investment['amount'];

            $expected_profit = (float) $investment['expected_profit'];

            $profit_earned = (float) $investment['profit_earned'];

            $start_time = strtotime($investment['start_date']);
            $end_time = strtotime($investment['end_date']);

            if (!$start_time || !$end_time || $end_time <= $start_time) {
                continue;
            }

            // Stop profit calculation at maturity.
            $calculation_time = min($now, $end_time);

            $elapsed = max(0, $calculation_time - $start_time);

            $duration = $end_time - $start_time;

            // Calculate cumulative profit.
            $target_profit = round(
                $expected_profit * ($elapsed / $duration),
                2
            );

            $target_profit = min(
                $expected_profit,
                max(0, $target_profit)
            );

            // Calculate profit not previously recorded.
            $new_profit = round(
                $target_profit - $profit_earned,
                2
            );

            $new_profit = max(0, $new_profit);

            $updated_profit = round(
                $profit_earned + $new_profit,
                2
            );

            // Check investment maturity.
            $is_matured = ($now >= $end_time);

            $new_status = $is_matured ? 'Completed' : 'Active';

            $last_update = date(
                "Y-m-d H:i:s",
                $calculation_time
            );

            // Update investment record.
            $update = mysqli_prepare(
                $conn,
                "UPDATE user_investments
                 SET profit_earned = ?,
                     last_profit_update = ?,
                     status = ?
                 WHERE id = ?
                   AND status = 'Active'"
            );

            if (!$update) {
                throw new Exception("Unable to prepare investment update.");
            }

            mysqli_stmt_bind_param(
                $update,
                "dssi",
                $updated_profit,
                $last_update,
                $new_status,
                $investment_id
            );

            if (!mysqli_stmt_execute($update)) {
                throw new Exception("Unable to update investment.");
            }

            mysqli_stmt_close($update);

            // Only credit the wallet when the investment matures.
            if ($is_matured) {

                // Return original capital plus outstanding profit.
                $wallet_credit = round(
                    $amount + $new_profit,
                    2
                );

                $credit = mysqli_prepare(
                    $conn,
                    "UPDATE users
                     SET balance = balance + ?
                     WHERE id = ?"
                );

                if (!$credit) {
                    throw new Exception("Unable to prepare wallet update.");
                }

                mysqli_stmt_bind_param(
                    $credit,
                    "di",
                    $wallet_credit,
                    $user_id
                );

                if (
                    !mysqli_stmt_execute($credit) ||
                    mysqli_stmt_affected_rows($credit) !== 1
                ) {
                    throw new Exception("Unable to credit user wallet.");
                }

                mysqli_stmt_close($credit);
            }

        } // End foreach loop.

        mysqli_commit($conn);

        return true;

    } catch (Throwable $e) {

        mysqli_rollback($conn);

        error_log("Investment profit error: " . $e->getMessage());

        return false;
    }
}

?>