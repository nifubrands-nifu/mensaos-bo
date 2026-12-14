<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** Every Blade view must compile to valid PHP. A directive glued to the word before it (`@endif@if`) is not seen by Blade and breaks the page. */
class ViewsCompileTest extends TestCase
{
    public function test_every_view_compiles_to_valid_php(): void
    {
        $bad = [];
        foreach ((new Finder)->files()->in(resource_path('views'))->name('*.blade.php') as $f) {
            $src = $f->getContents();
            if (preg_match('/[A-Za-z0-9_]@(?:if|elseif|else|endif|foreach|endforeach|forelse|empty|endforelse|unless|endunless|php|endphp|include)\b/', $src, $m) && ! str_contains($src, 'mailto:')) {
                $bad[] = $f->getRelativePathname().' has a directive stuck to the word before it: '.$m[0];
            }
            try {
                token_get_all(Blade::compileString($src), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $bad[] = $f->getRelativePathname().': '.$e->getMessage().' on line '.$e->getLine();
            }
        }
        $this->assertSame([], $bad, implode("\n", $bad));
    }
}
