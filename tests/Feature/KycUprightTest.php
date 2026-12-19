<?php

namespace Tests\Feature;

use App\Support\Kyc;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phone photos tagged "turn me" are stored upright, with the untouched original kept (19 Dec: sideways IDs). */
class KycUprightTest extends TestCase
{
    /** A 1600×800 JPEG (landscape pixels) tagged EXIF Orientation $o, as a phone held upright saves it. */
    private function tagged(int $o): string
    {
        $img = imagecreatetruecolor(1600, 800);
        imagefilledrectangle($img, 0, 0, 799, 799, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = ob_get_clean();
        // APP1 "Exif": little-endian TIFF, one IFD entry: 0x0112 Orientation, SHORT, count 1, value $o
        $tiff = "II*\x00".pack('V', 8).pack('v', 1).pack('vvVv', 0x0112, 3, 1, $o)."\x00\x00".pack('V', 0);
        $app1 = "Exif\x00\x00".$tiff;

        return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    public function test_a_photo_tagged_to_turn_is_stored_upright_and_the_original_kept(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('kyc/1/id_front-x.jpg', $this->tagged(6));
        $this->assertSame(6, (int) (exif_read_data(Storage::disk('local')->path('kyc/1/id_front-x.jpg'))['Orientation'] ?? 0));

        $original = Kyc::upright('kyc/1/id_front-x.jpg');

        $this->assertSame('kyc/1/id_front-x-original.jpg', $original);
        $this->assertTrue(Storage::disk('local')->exists($original));
        [$w, $h] = getimagesize(Storage::disk('local')->path('kyc/1/id_front-x.jpg'));
        $this->assertSame([800, 1600], [$w, $h]);   // turned upright
        $this->assertSame(1, (int) (@exif_read_data(Storage::disk('local')->path('kyc/1/id_front-x.jpg'))['Orientation'] ?? 1));   // no tag left

        Storage::disk('local')->put('kyc/1/id_back-x.jpg', $this->tagged(1));
        $this->assertNull(Kyc::upright('kyc/1/id_back-x.jpg'));   // already upright: untouched, no copy
    }
}
