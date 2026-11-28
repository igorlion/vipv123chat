<?php
$size = ($_GET['size'] ?? '') === '512' ? 512 : 192;
header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
$im=imagecreatetruecolor($size,$size);
$blue=imagecolorallocate($im,37,99,235);
$white=imagecolorallocate($im,255,255,255);
imagefill($im,0,0,$blue);
$scale=$size/512;
$poly=[130,153,382,153,382,328,236,328,166,382,166,328,130,328];
$poly=array_map(static fn($n)=>(int)round($n*$scale),$poly);
imagefilledpolygon($im,$poly,$white);
foreach([202,256,310] as $x)imagefilledellipse($im,(int)($x*$scale),(int)(240*$scale),(int)(23*$scale),(int)(23*$scale),$blue);
imagepng($im);imagedestroy($im);
