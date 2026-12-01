<?php
require __DIR__.'/../DGV7.0-SAAS/func/bc-video-evidence.php';
$n=0;function ve($ok,$msg){$GLOBALS['n']++;if(!$ok)throw new RuntimeException($msg);}
$valid=['format'=>['duration'=>'8.02','format_name'=>'mov,mp4,m4a,3gp,3g2,mj2'],'streams'=>[['codec_type'=>'video','codec_name'=>'h264','width'=>640,'height'=>480],['codec_type'=>'audio','codec_name'=>'aac']]];
ve(bc_video_evidence_metadata_valid($valid),'bounded AV accepted');
foreach([0,0.9,9.1,'N/A','not numeric',[],INF,NAN] as $duration){$m=$valid;$m['format']['duration']=$duration;ve(!bc_video_evidence_metadata_valid($m),'duration refused');}
foreach(['audio','video'] as $type){$m=$valid;$m['streams']=array_values(array_filter($m['streams'],fn($v)=>$v['codec_type']===$type));ve(!bc_video_evidence_metadata_valid($m),'missing track refused');}
$m=$valid;$m['streams'][]=$m['streams'][0];ve(!bc_video_evidence_metadata_valid($m),'extra video refused');
foreach([0,159,1921,99999,'640'] as $width){$m=$valid;$m['streams'][0]['width']=$width;ve(!bc_video_evidence_metadata_valid($m),'invalid dimensions');}
$m=$valid;$m['streams'][0]['disposition']=['attached_pic'=>1];ve(!bc_video_evidence_metadata_valid($m),'cover art not camera video');
$m=$valid;$m['streams'][0]['codec_name']='mjpeg';ve(!bc_video_evidence_metadata_valid($m),'unsupported video codec');
$m=$valid;$m['streams'][1]['duration']='60';ve(!bc_video_evidence_metadata_valid($m),'long audio refused');
$m=$valid;$m['format']['format_name']='hls';ve(!bc_video_evidence_metadata_valid($m),'playlist refused');
$m=$valid;unset($m['format']['duration']);$m['format']['format_name']='matroska,webm';$m['packets']=[['pts_time'=>'0','duration_time'=>'.02'],['pts_time'=>'7.98','duration_time'=>'.02']];ve(bc_video_evidence_metadata_valid($m),'browser WebM without duration uses packet clock');
$m['packets']=[['pts_time'=>'0','duration_time'=>'2.2'],['pts_time'=>'3.8','duration_time'=>'.03']];ve(bc_video_evidence_metadata_valid($m),'webcam frame-drop span up to 3s accepted');
$m['packets'][1]['pts_time']='60';ve(!bc_video_evidence_metadata_valid($m),'long packet clock refused');

// Unknown-size multi-cluster WebM (Chrome/Android MediaRecorder output)
$ebml_size = function(int $n): string {
    if ($n < 127) return chr(0x80 | $n);
    return pack('n', 0x4000 | $n);
};
$ebml_el = function(string $id, string $payload, bool $unknown = false) use ($ebml_size): string {
    return $id . ($unknown ? "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" : $ebml_size(strlen($payload))) . $payload;
};
$webm = $ebml_el("\x1A\x45\xDF\xA3", $ebml_el("\x42\x82", "webm"))
    . $ebml_el("\x18\x53\x80\x67",
        $ebml_el("\x16\x54\xAE\x6B",
            $ebml_el("\xAE", $ebml_el("\x83", "\x01") . $ebml_el("\x86", "V_VP8") . $ebml_el("\xE0", $ebml_el("\xB0", pack('n', 480)) . $ebml_el("\xBA", pack('n', 360))))
            . $ebml_el("\xAE", $ebml_el("\x83", "\x02") . $ebml_el("\x86", "A_OPUS"))
        )
        . $ebml_el("\x1F\x43\xB6\x75", $ebml_el("\xE7", "\x00") . $ebml_el("\xA3", "\x81\x00\x00\x80"), true)
        . $ebml_el("\x1F\x43\xB6\x75", $ebml_el("\xE7", pack('n', 3600)) . $ebml_el("\xA3", "\x81\x00\x00\x80"), true),
    true);
$webm_meta = bc_video_evidence_parse_webm($webm);
ve(is_array($webm_meta) && bc_video_evidence_metadata_valid($webm_meta), 'unknown-size multi-cluster WebM accepted');

// Fragmented MP4 (Safari/iOS MediaRecorder output where mvhd.duration = 0 and duration lives in moof/trun)
$box = function(string $t, string $p): string { return pack('N', 8 + strlen($p)) . $t . $p; };
$tkhd_v = str_repeat("\x00", 12) . pack('N', 1) . str_repeat("\x00", 60) . pack('nnnn', 480, 0, 360, 0);
$tkhd_a = str_repeat("\x00", 12) . pack('N', 2) . str_repeat("\x00", 68);
$fmp4 = $box('ftyp', "isom\x00\x00\x02\x00isomiso2mp41")
    . $box('moov',
        $box('mvhd', str_repeat("\x00", 12) . pack('NN', 1000, 0) . str_repeat("\x00", 80))
        . $box('trak', $box('tkhd', $tkhd_v) . $box('mdia',
            $box('mdhd', str_repeat("\x00", 12) . pack('NN', 1000, 0) . str_repeat("\x00", 4))
            . $box('hdlr', str_repeat("\x00", 8) . 'vide' . str_repeat("\x00", 12))
            . $box('minf', $box('stbl', $box('stsd', str_repeat("\x00", 8) . pack('N', 16) . 'avc1' . str_repeat("\x00", 8))))
        ))
        . $box('trak', $box('tkhd', $tkhd_a) . $box('mdia',
            $box('mdhd', str_repeat("\x00", 12) . pack('NN', 48000, 0) . str_repeat("\x00", 4))
            . $box('hdlr', str_repeat("\x00", 8) . 'soun' . str_repeat("\x00", 12))
            . $box('minf', $box('stbl', $box('stsd', str_repeat("\x00", 8) . pack('N', 16) . 'mp4a' . str_repeat("\x00", 8))))
        ))
    )
    . $box('moof', $box('traf',
        $box('tfhd', pack('NNN', 0x000008, 1, 1000))
        . $box('tfdt', pack('NN', 0, 0))
        . $box('trun', pack('NN', 0, 2))
    ))
    . $box('mdat', str_repeat("\x00", 64))
    . $box('moof', $box('traf',
        $box('tfhd', pack('NNN', 0x000008, 1, 1000))
        . $box('tfdt', pack('NN', 0, 2000))
        . $box('trun', pack('NN', 0, 2))
    ))
    . $box('mdat', str_repeat("\x00", 64));
$fmp4_meta = bc_video_evidence_parse_mp4($fmp4);
ve(is_array($fmp4_meta) && bc_video_evidence_metadata_valid($fmp4_meta), 'fragmented MP4 (fMP4) with moof/trun duration accepted');
ve(!bc_video_evidence_inspect(__FILE__,'video/mp4'),'nonmedia unavailable inspector refused');ve(!bc_video_evidence_inspect(__FILE__,'application/pdf'),'bad mime refused');
foreach(['SAAS','NON-SAAS'] as $ed){ve(file_get_contents(__DIR__.'/../DGV7.0-'.$ed.'/func/bc-video-evidence.php')===file_get_contents(__DIR__.'/../DGV7.0-SAAS/func/bc-video-evidence.php'),'edition parity');}
ve(strpos(implode(' ',bc_video_evidence_command('/usr/bin/ffprobe','video/webm','/tmp/fixture')),'packet=')===false,'metadata probe cannot implicitly enumerate audio packets');
ve(in_array('v:0',bc_video_evidence_command('/usr/bin/ffprobe','video/webm','/tmp/fixture',true),true),'clock probe selects video only');
echo "$n video evidence checks passed\n";
