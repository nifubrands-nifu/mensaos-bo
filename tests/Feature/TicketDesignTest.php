<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TicketImage;
use App\Models\TicketTemplate;
use App\Services\TicketDesign;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Ticket templates: layout, colour, pictures kept as JPEG, per-event overrides, and a real PDF preview. */
class TicketDesignTest extends TestCase
{
    private function png(int $w = 300, int $h = 100): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 60));
        $p = tempnam(sys_get_temp_dir(), 'tk').'.png';
        imagepng($im, $p);

        return $p;
    }

    public function test_a_design_keeps_its_pictures_as_jpeg_and_an_event_picture_wins(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $svc = app(TicketDesign::class);
        $t = $svc->save($m, null, ['name' => 'Valentine', 'layout' => 'banner', 'accent' => '#7A1F3D', 'show_logo' => true, 'is_default' => true, 'site_id' => $site->id, 'footer' => 'No refunds']);
        $svc->putImage($m, 'template', $t->id, 'logo', new UploadedFile($this->png(), 'logo.png', 'image/png', null, true));
        $img = TicketImage::where('owner_type', 'template')->where('owner_id', $t->id)->firstOrFail();
        $this->assertStringStartsWith("\xFF\xD8", $img->bytes());   // JPEG magic

        $e = new Event(['id' => 5, 'site_id' => $site->id, 'ticket_tagline' => 'Candlelit']);
        $d = $svc->forEvent($e);
        $this->assertSame('banner', $d['layout']);
        $this->assertNotNull($d['logo']);
        $this->assertNull($d['feature']);
        $this->assertSame('Candlelit', $d['tagline']);

        $svc->putImage($m, 'event', 5, 'feature', new UploadedFile($this->png(800, 400), 'f.png', 'image/png', null, true));
        $this->assertNotNull($svc->forEvent($e)['feature']);
    }

    public function test_bad_pictures_and_bad_colours_are_refused(): void
    {
        $m = $this->user('manager');
        $svc = app(TicketDesign::class);
        $f = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($f, '<?php echo 1;');
        $code = function (callable $fn) {
            try {
                $fn();
            } catch (ApiError $e) {
                return $e->errorCode;
            }

            return 'OK';
        };
        $this->assertSame('PICTURE_TYPE', $code(fn () => $svc->putImage($m, 'template', 1, 'logo', new UploadedFile($f, 'a.png', 'image/png', null, true))));
        $this->assertSame('INVALID', $code(fn () => $svc->save($m, null, ['name' => 'X', 'layout' => 'banner', 'accent' => 'red'])));
        $this->assertSame('INVALID', $code(fn () => $svc->save($m, null, ['name' => 'X', 'layout' => 'cube', 'accent' => '#112233'])));
    }

    public function test_the_preview_is_a_real_pdf_and_the_editor_page_opens(): void
    {
        $m = $this->user('manager');
        $t = TicketTemplate::create(['name' => 'Plain', 'layout' => 'poster', 'accent' => '#112233', 'show_logo' => true]);
        $r = $this->actingAs($m)->get(route('bq.tickets.designs.preview', $t))->assertOk();
        $this->assertStringStartsWith('%PDF', $r->getContent());
        $this->actingAs($m)->get(route('bq.tickets.designs', ['template' => $t->id]))->assertOk()->assertSee('Ticket designs')->assertSee('Plain');
    }

    public function test_the_standard_ticket_previews_before_anything_is_saved(): void
    {
        $m = $this->user('manager');
        $r = $this->actingAs($m)->get(route('bq.tickets.designs'))->assertOk()->assertSee('Standard ticket')->assertSee('livePrev');
        $pdf = $this->actingAs($m)->get(route('bq.tickets.designs.sample', ['layout' => 'standard', 'accent' => '#C2410C']))->assertOk();
        $pdf->assertHeader('X-Frame-Options', 'SAMEORIGIN');   // the design page shows it in a frame
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('/MediaBox [0 0 640 270]', $pdf->getContent());
        $this->assertSame('standard', app(TicketDesign::class)->forEvent(new Event(['id' => 0, 'site_id' => null]))['layout']);
        // a bad colour or layout falls back instead of failing
        $this->actingAs($m)->get(route('bq.tickets.designs.sample', ['layout' => 'cube', 'accent' => 'red']))->assertOk();
    }
}
