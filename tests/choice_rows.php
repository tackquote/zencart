<?php
/** The module's own table of chosen options, for the tests of both of its users. */
class ChoiceRows
{
    /** choice_id => row */
    public static $rows = array();
    public static $made = false;
    public static $mayCreate = true;
    /** The database's clock, in months. */
    public static $month = 0;

    /** The rows a statement on that table answers, or null for any other statement. */
    public static function answer($sql)
    {
        if (strpos($sql, 'SHOW TABLES LIKE') === 0 && strpos($sql, 'tackquote\\_choice') !== false) {
            return self::$made ? array(array('t' => 'tackquote_choice')) : array();
        }
        if (strpos($sql, 'zc_tackquote_choice') === false) {
            return null;
        }
        if (!self::$made) {
            throw new Exception('No table: ' . $sql);
        }
        if (preg_match("/^SELECT choice_id .* hash = '(\w{64})'$/s", $sql, $m)) {
            foreach (self::$rows as $id => $row) {
                if ($row['hash'] === $m[1]) {
                    return array(array('choice_id' => (string) $id));
                }
            }

            return array();
        }
        if (preg_match("/^INSERT IGNORE INTO .*VALUES \('(\w{64})', (\d+), '(.*)', now\(\)\)$/s", $sql, $m)) {
            self::$rows[self::$rows ? max(array_keys(self::$rows)) + 1 : 1] = array('month' => self::$month, 'hash' => $m[1], 'products_id' => $m[2], 'choice' => stripslashes($m[3]));

            return array();
        }
        if (preg_match('/^UPDATE \w+ SET date_added = now\(\) WHERE choice_id = (\d+)$/', $sql, $m)) {
            self::$rows[(int) $m[1]]['month'] = self::$month;

            return array();
        }
        if (preg_match('/^DELETE FROM \w+ WHERE date_added < DATE_SUB\(now\(\), INTERVAL (\d+) MONTH\) LIMIT \d+$/', $sql, $m)) {
            foreach (self::$rows as $id => $row) {
                if ($row['month'] < self::$month - (int) $m[1]) {
                    unset(self::$rows[$id]);
                }
            }

            return array();
        }
        if (preg_match('/^SELECT choice .* choice_id = (\d+) AND products_id = (\d+)$/s', $sql, $m)) {
            $row = isset(self::$rows[(int) $m[1]]) ? self::$rows[(int) $m[1]] : null;

            return $row !== null && $row['products_id'] === $m[2] ? array(array('choice' => $row['choice'])) : array();
        }
        throw new Exception('Unexpected query: ' . $sql);
    }
}

/** The real class, with the one statement that goes around `$db->Execute()` stood in for. */
class TestChoice extends TackChosenOptions
{
    protected function createTable($sql)
    {
        ChoiceRows::$made = ChoiceRows::$mayCreate && strpos($sql, 'CREATE TABLE IF NOT EXISTS zc_tackquote_choice (') === 0;
    }
}
