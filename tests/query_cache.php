<?php
/**
 * Zen Cart's `$db->Execute()` as far as it remembers: the same SELECT in one request is answered
 * from memory, whatever was written in between, unless the last argument says to forget it
 * (includes/classes/query_cache.php and query_factory.php query(), v1.5.6 to v2.2.0).
 */
trait RemembersQueries
{
    private $remembered = array();

    public function Execute($sql, $limit = false, $cache = false, $seconds = 0, $forget = false)
    {
        $select = stripos($sql, 'SELECT') === 0;
        $key = $this->request() . $sql;
        if ($select && !$forget && isset($this->remembered[$key])) {
            return clone $this->remembered[$key];
        }
        $rows = $this->run($sql);
        if ($select) {
            $this->remembered[$key] = clone $rows;
        }

        return $rows;
    }

    /** What makes it another request, with nothing remembered. */
    protected function request()
    {
        return '';
    }

    public function forget()
    {
        $this->remembered = array();
    }
}
