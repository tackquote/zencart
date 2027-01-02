<?php
/**
 * What a shopper chose on the product page, kept until the order of the quote is placed: the
 * module's own table `tackquote_choice`.
 *
 * A quote line names its options to TackQuote as `<option id>:<value id>` pairs, and its order
 * gets the same pairs back. Ticked boxes, a text and a file do not fit in that, so such a choice
 * is kept here and the line names its row: `9999999999:<row>`. No option can have that id, because
 * Zen Cart's id columns are INT. Only this store reads it, and a shopper's browser cannot name a
 * row: what it posts is looked up among the product's own options.
 *
 * "Nothing chosen" is kept too, so an order can tell it from a line that does not say.
 */
class TackChosenOptions
{
    const TABLE = 'tackquote_choice';
    const MARK = '9999999999:';
    /** The store cannot know which quotes are still open, so a choice is kept this long after its last quote. */
    const KEEP_MONTHS = 24;
    const MAX_BYTES = 60000;

    /** A choice without anything in it: option id => value ids, text, or file name. */
    const NOTHING = array('values' => array(), 'texts' => array(), 'files' => array());

    /**
     * Keep a choice; the same one is kept once.
     *
     * @param int   $productId
     * @param array $choice    as NOTHING
     *
     * @return string what the quote line names it by, or '' when it could not be kept. The line
     *                then does not say what was chosen, and its order says so.
     */
    public function keep($productId, $choice)
    {
        global $db;

        $json = json_encode($choice);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES || !$this->hasTable(true)) {
            return '';
        }
        $hash = hash('sha256', (int) $productId . ' ' . $json);
        $find = "SELECT choice_id FROM " . DB_PREFIX . self::TABLE . " WHERE hash = '" . $hash . "'";
        // The last argument: Zen Cart answers the same SELECT again from memory, and would not see
        // the row written in between.
        $row = $db->Execute($find, false, false, 0, true);
        if (!$row->EOF) {
            $db->Execute("UPDATE " . DB_PREFIX . self::TABLE . " SET date_added = now() WHERE choice_id = " . (int) $row->fields['choice_id']);
        } else {
            $db->Execute("DELETE FROM " . DB_PREFIX . self::TABLE . " WHERE date_added < DATE_SUB(now(), INTERVAL " . self::KEEP_MONTHS . " MONTH) LIMIT 500");
            $db->Execute(
                "INSERT IGNORE INTO " . DB_PREFIX . self::TABLE . " (hash, products_id, choice, date_added)
                 VALUES ('" . $hash . "', " . (int) $productId . ", '" . zen_db_input($json) . "', now())"
            );
            $row = $db->Execute($find, false, false, 0, true);
        }

        return $row->EOF ? '' : self::MARK . (int) $row->fields['choice_id'];
    }

    /**
     * @param string $option
     *
     * @return bool
     */
    public static function isKept($option)
    {
        return strpos($option, self::MARK) === 0;
    }

    /**
     * @param string $option
     * @param int    $productId
     *
     * @return array|null null when it is not here (any more), or was made for another product
     */
    public function find($option, $productId)
    {
        global $db;

        $id = substr($option, strlen(self::MARK));
        if (!self::isKept($option) || !ctype_digit($id) || !$this->hasTable(false)) {
            return null;
        }
        $row = $db->Execute(
            "SELECT choice FROM " . DB_PREFIX . self::TABLE . "
             WHERE choice_id = " . (int) $id . " AND products_id = " . (int) $productId
        );
        $choice = $row->EOF ? null : json_decode((string) $row->fields['choice'], true);

        return is_array($choice) ? $choice + self::NOTHING : null;
    }

    /**
     * Looked for first: `$db->Execute()` ends the whole request when a table is not there.
     *
     * @param bool $make
     *
     * @return bool
     */
    private function hasTable($make)
    {
        global $db;

        $look = "SHOW TABLES LIKE '" . addcslashes(DB_PREFIX . self::TABLE, '_%') . "'";
        if (!$db->Execute($look)->EOF) {
            return true;
        }
        if (!$make) {
            return false;
        }
        $this->createTable(
            "CREATE TABLE IF NOT EXISTS " . DB_PREFIX . self::TABLE . " (
               choice_id int(11) NOT NULL auto_increment,
               hash char(64) NOT NULL,
               products_id int(11) NOT NULL,
               choice mediumtext NOT NULL,
               date_added datetime NOT NULL,
               PRIMARY KEY (choice_id),
               UNIQUE KEY idx_hash_tack (hash)
             )"
        );

        return !$db->Execute($look)->EOF;
    }

    /** Not `$db->Execute()`: that ends the whole request when the database refuses. */
    protected function createTable($sql)
    {
        global $db;

        try {
            mysqli_query($db->link, $sql);
        } catch (Throwable $e) {
            // Looked for again above. mysqli answers false or throws, by PHP version.
        }
    }
}
