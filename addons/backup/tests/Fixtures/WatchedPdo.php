<?php

// Runs a callback once, when the first rows of a dump are read.
class WatchedPdo extends PDO
{
    public ?Closure $whenReading = null;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->whenReading !== null && preg_match('~^SELECT `.+` FROM (`.+`)$~', $query, $table)) {
            [$whenReading, $this->whenReading] = [$this->whenReading, null];
            $whenReading($table[1]);
        }

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
