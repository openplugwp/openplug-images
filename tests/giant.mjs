// Giant photos made smaller where they are, and put back. These are the only files of others the plugin touches. Called by test.mjs.
import { check, php, wp } from './lib.mjs';
const NS = '\\OpenPlug\\Images\\';
const make = `
require_once ABSPATH.'wp-admin/includes/image.php';
$dir=wp_upload_dir()['path'];add_filter('big_image_size_threshold','__return_false',99);add_filter('wp_image_maybe_exif_rotate','__return_zero',99);ini_set('memory_limit','1G');
$photo=function($name,$w,$h,$turn=0,$seed=1)use($dir){mt_srand($seed);$e='.png'===substr($name,-4)?1:3;$i=imagecreatetruecolor($w,$h);for($x=0;$x<$w;$x+=$e)for($y=0;$y<$h;$y+=$e)imagefilledrectangle($i,$x,$y,$x+$e-1,$y+$e-1,imagecolorallocate($i,mt_rand(0,255),mt_rand(0,255),mt_rand(0,255)));
  imagefilledrectangle($i,0,0,(int)($w/4),(int)($h/4),imagecolorallocate($i,255,0,0));$f="$dir/$name";
  if('.png'===substr($name,-4)){imagesavealpha($i,true);imagealphablending($i,false);imagefilledrectangle($i,(int)($w/2),(int)($h/2),$w-1,$h-1,imagecolorallocatealpha($i,0,0,0,127));imagepng($i,$f);}
  else{imagejpeg($i,$f,95);$tiff="II*\\0".pack('V',8).pack('v',2).pack('vvVV',0x0112,3,1,$turn?$turn:1).pack('vvVV',0x013B,2,8,38).pack('V',0)."Vendemm\\0";$d=file_get_contents($f);$e="Exif\\0\\0".$tiff;file_put_contents($f,"\\xFF\\xD8\\xFF\\xE1".pack('n',strlen($e)+2).$e.substr($d,2));}
  return $f;};
$add=function($f){$id=wp_insert_attachment(array('post_mime_type'=>wp_get_image_mime($f),'post_title'=>basename($f),'post_status'=>'inherit'),$f);wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$f));return $id;};
$go=function($kind){$s=${NS}start_job($kind);for($n=0;$n<60&&${NS}is_open(${NS}job());$n++)do_action('openplug_images_queue');return array($s,${NS}job());};
$look=function($id){clearstatcache();$f=get_attached_file($id);$d=wp_get_attachment_metadata($id);$s=getimagesize($f);$x=function_exists('exif_read_data')&&'image/jpeg'===$s['mime']?@exif_read_data($f):array();$x=$x?$x:array();return array('file'=>basename($f),'md5'=>md5_file($f),'w'=>$s[0],'h'=>$s[1],'mw'=>$d['width'],'mh'=>$d['height'],'bytes'=>filesize($f),'mb'=>isset($d['filesize'])?$d['filesize']:0,'turn'=>isset($x['Orientation'])?$x['Orientation']:0,'artist'=>isset($x['Artist'])?$x['Artist']:'');};
$corner=function($id,$x,$y){$f=get_attached_file($id);$i='.png'===substr($f,-4)?imagecreatefrompng($f):imagecreatefromjpeg($f);$c=imagecolorsforindex($i,imagecolorat($i,$x,$y));return $c['red']>200&&$c['green']<60&&$c['blue']<60?'red':($c['alpha']>120?'clear':'other');};
// The work in the background may be writing a copy of another photo right now: only that is waited for.
$left=function()use($dir){for($n=0;$n<30&&glob("$dir/*.openplug.{webp,avif}",GLOB_BRACE);$n++)sleep(1);return array_map('basename',array_merge(glob("$dir/*.openplug.*"),glob("$dir/*.signed")));};
$store=wp_upload_dir()['basedir'].'/openplug-images/originals';$kept=function()use($store){return is_dir($store)?iterator_count(new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store,FilesystemIterator::SKIP_DOTS)),'/\\.(jpe?g|png)$/')):0;};
`;
const run = (code) => php(make + code);

const ids = run(`$r=array('wide'=>$add($photo('giant-wide.jpg',4000,3000)),'turned'=>$add($photo('giant-turned.jpg',4000,3000,6,2)),'png'=>$add($photo('giant-clear.png',3200,2112,0,3)),'small'=>$add($photo('giant-not.jpg',1200,800,0,4)));
$f=get_attached_file($r['wide']);$b=wp_insert_attachment(array('post_mime_type'=>'image/jpeg','post_title'=>'twin','post_status'=>'inherit'),$f);update_post_meta($b,'_wp_attached_file',get_post_meta($r['wide'],'_wp_attached_file',true));wp_update_attachment_metadata($b,wp_get_attachment_metadata($r['wide']));$r['twin']=$b;
$r['edited']=$add($photo('giant-edited.jpg',3600,2400,0,5));return $r;`);
const all = () => run(`$r=array();foreach(${`json_decode('${JSON.stringify(ids)}',true)`} as $n=>$i)$r[$n]=$look($i);return $r;`);
const first = all();
check('giant: before, the photos are as uploaded', first.wide.w === 4000 && first.turned.artist === 'Vendemm' && first.turned.turn === 6, JSON.stringify(first));
// The work in the background may be at it: then we wait for our turn.
const lying = run(`for($n=0;$n<60&&null===${NS}convert(${ids.turned});$n++)sleep(1);$f=get_attached_file(${ids.turned});$r=glob("$f.*");$i=$r?imagecreatefromstring(file_get_contents($r[0])):null;return $i?array(imagesx($i),imagesy($i)):$r;`);
check('giant: the copy of a large photo on its side is upright', lying[0] === 3000 && lying[1] === 4000, JSON.stringify(lying));
const shrunk = run(`$r=$go('shrink');return array($r,$left(),$kept());`);
const small = all();
check('giant: smaller, same address', small.wide.w === 2560 && small.wide.h === 1920 && small.wide.file === first.wide.file && small.wide.bytes < first.wide.bytes, JSON.stringify([shrunk, small.wide]));
check('giant: WordPress knows the new measures', ['wide', 'turned', 'png', 'twin', 'edited'].every((n) => small[n].w === small[n].mw && small[n].h === small[n].mh && small[n].bytes === small[n].mb), JSON.stringify(small));
check('giant: the same file in two languages is made smaller once', small.twin.md5 === small.wide.md5 && small.twin.mw === 2560);
// A camera on its side: drawn upright, and it does not say any more that it is to be turned.
check('giant: a photo on its side is turned once', small.turned.h === 2560 && small.turned.w === 1920 && small.turned.turn <= 1 && run(`return $corner(${ids.turned},1900,20);`) === 'red', JSON.stringify([small.turned, run(`return array($corner(${ids.turned},20,20),$corner(${ids.turned},1900,20));`)]));
check('giant: the author stays written in it', small.wide.artist === 'Vendemm' && small.turned.artist === 'Vendemm', JSON.stringify([small.wide, small.turned]));
check('giant: a clear background stays clear', small.png.w === 2560 && run(`return $corner(${ids.png},2500,1650);`) === 'clear', JSON.stringify(small.png));
check('giant: one that is not is not touched', small.small.md5 === first.small.md5);
check('giant: nothing half done is left, and the large ones are kept', shrunk[1].length === 0 && shrunk[2] >= 4, JSON.stringify(shrunk));
// Its copies too, on a site that asked WordPress not to turn the photos.
const copies = run(`for($n=0;$n<60&&null===${NS}convert(${ids.turned});$n++)sleep(1);$f=get_attached_file(${ids.turned});$r=glob("$f.*");$i=$r?imagecreatefromstring(file_get_contents($r[0])):null;return $i?array(imagesx($i),imagesy($i)):$r;`);
check('giant: the copy of a photo on its side is upright', copies[0] === 1920 && copies[1] === 2560, JSON.stringify(copies));
const twice = run(`$go('shrink');return $kept();`);
check('giant: a second time changes nothing', JSON.stringify(all()) === JSON.stringify(small) && twice === shrunk[2]);

// One is replaced by its owner meanwhile: putting back must not take that away.
run(`file_put_contents(get_attached_file(${ids.edited}),file_get_contents($photo('giant-other.jpg',1000,700,0,9)));return 1;`);
const other = all().edited.md5;
run(`return $go('restore');`);
const back = all();
check('giant: put back, byte by byte', ['wide', 'turned', 'png', 'twin'].every((n) => back[n].md5 === first[n].md5 && back[n].mw === first[n].mw && back[n].mh === first[n].mh), JSON.stringify([first, back]));
check('giant: a photo replaced meanwhile stays', back.edited.md5 === other);

// PHP is stopped, or the disk refuses, at the worst moments.
const stopped = run(`$id=${ids.wide};$f=get_attached_file($id);add_filter('update_post_metadata',function($n,$i,$k){if('_openplug_images_until'===$k)throw new Exception('stop');return $n;},10,3);try{${NS}shrink($id);}catch(Exception $e){}return array(md5_file($f),${NS}originals());`);
check('giant: stopped before the exchange, the photo is the one of before', stopped[0] === first.wide.md5, JSON.stringify(stopped));
run(`return $go('shrink');`);
check('giant: and the next time it is made smaller', all().wide.w === 2560, JSON.stringify(all().wide));
run(`return $go('restore');`);
check('giant: and goes back whole', all().wide.md5 === first.wide.md5, JSON.stringify([first.wide, all().wide]));

// Stopped for real: nothing after that moment runs.
const killed = (code, hook, key = '') => { try { wp('eval', `${make} add_filter('${hook}',function($v,$i=0,$k=''){if(${key ? `$k==='${key}'` : 'true'})posix_kill(getmypid(),9);return $v;},1,3);${code}`); return false; } catch { return true; } };
const state = () => run(`return array($look(${ids.wide}),$look(${ids.twin}),get_post_meta(${ids.wide},'_openplug_images_until',true).get_post_meta(${ids.twin},'_openplug_images_until',true),$left());`);
for (const [when, hook, key] of [['before the exchange', 'added_post_meta', '_openplug_images_until'], ['after the exchange', 'wp_update_attachment_metadata']]) {
  const dead = killed(`${NS}shrink(${ids.wide});`, hook, key);
  run(`return $go('shrink');`);
  const now = state();
  check(`giant: stopped ${when}, the next time it is smaller and WordPress knows`, dead && now[0].w === 2560 && now[0].mw === 2560 && now[1].mw === 2560 && now[0].mb === now[0].bytes && now[3].length === 0, JSON.stringify([dead, now]));
  const again = killed(`foreach(array(${ids.wide},${ids.twin}) as $i)${NS}put_back($i);`, 'wp_update_attachment_metadata');
  run(`return $go('restore');`);
  const then = state();
  check(`giant: stopped ${when}, and stopped while it goes back: whole, and WordPress knows`, again && then[0].md5 === first.wide.md5 && then[0].mw === 4000 && then[1].mw === 4000 && then[2] === '', JSON.stringify([again, then]));
}
const hold = run(`$a=$add($photo('giant-hold.jpg',3400,2300,0,8));$f=get_attached_file($a);$md5=md5_file($f);$b=wp_insert_attachment(array('post_mime_type'=>'image/jpeg','post_title'=>'hold','post_status'=>'inherit'),$f);wp_update_attachment_metadata($b,wp_get_attachment_metadata($a));${NS}shrink($a);$no='__return_empty_string';add_filter('wp_delete_file',$no);wp_delete_attachment($a,true);remove_filter('wp_delete_file',$no);$r=array(${NS}put_back($b),$md5===md5_file($f));wp_delete_attachment($b,true);return $r;`);
check('giant: a translation keeps the large photo when the other is deleted', hold.join() === 'true,true', hold);

// After 30 days the large ones go, and nothing else. Then the uninstall gives back those that are kept.
run(`$go('shrink');update_post_meta(${ids.png},'_openplug_images_until',time()-5);${NS}expire(5);return 1;`);
const late = run(`return array(get_post_meta(${ids.png},'_openplug_images_original',true),${NS}put_back(${ids.png}));`);
check('giant: after 30 days only that one is deleted', late[0] === '' && late[1] === false && all().png.w === 2560 && run(`return ${NS}originals()[0];`) >= 2, JSON.stringify(late));

export const afterUninstall = () => {
  const end = run(`return array(array_map($look,array(${ids.wide},${ids.turned})),is_dir($store),$left());`.replaceAll(NS, NS));
  check('giant: uninstalled, the large photos are back', end[0][0].md5 === first.wide.md5 && end[0][0].mw === 4000 && end[0][1].md5 === first.turned.md5 && !end[1] && end[2].length === 0, JSON.stringify(end));
  php(`foreach(json_decode('${JSON.stringify(Object.values(ids))}') as $i)wp_delete_attachment($i,true);return 1;`);
};
