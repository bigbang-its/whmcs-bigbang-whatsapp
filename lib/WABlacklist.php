<?php
namespace BigbangWA;

use WHMCS\Database\Capsule as DB;

class WABlacklist {

    public static function add($phoneNumber, $reason = null, $addedBy = null) {
        try {
            $phone = preg_replace('/\D/', '', (string) $phoneNumber);
            if (strlen($phone) < 7) {
                return ['success' => false, 'error' => 'Invalid phone number'];
            }
            if (DB::table('mod_bbwa_blacklist')->where('phone_number', $phone)->exists()) {
                return ['success' => false, 'error' => 'Number is already blacklisted'];
            }
            DB::table('mod_bbwa_blacklist')->insert([
                'phone_number' => (string) $phone,
                'phone_prefix' => substr($phone, 0, 3),
                'reason' => mb_substr((string) ($reason ?: 'Not specified'), 0, 255),
                'added_by' => (int) $addedBy,
            ]);
            return ['success' => true, 'message' => 'Number added to the blacklist'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public static function remove($phoneNumber) {
        $phone = preg_replace('/\D/', '', (string) $phoneNumber);
        DB::table('mod_bbwa_blacklist')->where('phone_number', $phone)->delete();
        return ['success' => true, 'message' => 'Number removed from the blacklist'];
    }

    public static function isBlacklisted($phoneNumber) {
        $phone = preg_replace('/\D/', '', (string) $phoneNumber);
        return $phone !== '' && DB::table('mod_bbwa_blacklist')->where('phone_number', $phone)->exists();
    }

    /** Blocks every client number that starts with the prefix (after normalisation). */
    public static function blockPrefix($prefix, $reason = null, $addedBy = null) {
        $prefix = preg_replace('/\D/', '', (string) $prefix);
        if (strlen($prefix) < 2) {
            return ['success' => false, 'error' => 'Prefix is too short'];
        }
        $added = 0;
        foreach (array_keys(WALists::clientsByPhone()) as $phone) {
            $phone = (string) $phone;
            if (strpos($phone, $prefix) === 0 && self::add($phone, $reason ?: "Blocked prefix: $prefix", $addedBy)['success']) {
                $added++;
            }
        }
        return ['success' => true, 'message' => "Blocked $added client numbers starting with $prefix"];
    }

    /** Lines of "number[,reason]" — from a textarea or a CSV file. */
    public static function importLines(array $lines, $defaultReason = null, $addedBy = null) {
        $imported = $skipped = 0;
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || stripos($line, 'phone') === 0) {
                continue;
            }
            [$phone, $reason] = array_pad(array_map('trim', str_getcsv($line)), 2, null);
            self::add($phone, $reason ?: $defaultReason, $addedBy)['success'] ? $imported++ : $skipped++;
        }
        return ['success' => true, 'message' => "Imported $imported numbers ($skipped skipped)"];
    }
}
