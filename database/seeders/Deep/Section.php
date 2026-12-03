<?php

namespace Database\Seeders\Deep;

/** One area of the deep demo. Implementations call Ctx::step() per table group and must be safe to run once on top of DemoDataSeeder's data. */
interface Section
{
    public static function key(): string;

    public static function run(Ctx $c): void;
}
