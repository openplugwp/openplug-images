// Difficult pictures, files of others, and what happens when a picture changes. Called by test.mjs, before the plugin is deleted.
import { copyFileSync, existsSync, mkdirSync, rmSync, rmdirSync, writeFileSync } from 'node:fs';
import { Browser, check, path, php, url, wp, wpAsync } from './lib.mjs';

const must = `${path}/wp-content/mu-plugins`;
const helper = `${must}/openplug-images-test.php`;
mkdirSync(must, { recursive: true });
copyFileSync(new URL('./cmyk.jpg', import.meta.url), `${path}/wp-content/uploads/cmyk-source.jpg`);
// No scheduled jobs while we look, an email sent by a page, and a server that can't write a format.
writeFileSync(helper, `<?php
remove_action( 'init', 'wp_cron' );
add_action( 'template_redirect', function () {
	if ( isset( $_GET['ops_mail'] ) ) {
		add_filter( 'pre_wp_mail', function ( $no, $mail ) { echo 'MAIL' . $mail['message'] . 'END'; return true; }, 10, 2 );
		wp_mail( 'a@example.com', 'Order', wp_get_attachment_image( (int) $_GET['ops_mail'], 'large' ) . str_repeat( '//aaaaaaaaaa', 100000 ) );
		exit;
	}
} );
if ( get_option( 'ops_no_avif' ) ) {
	add_filter( 'wp_image_editors', function () {
		class_exists( 'Ops_Editor', false ) || eval( 'class Ops_Editor extends WP_Image_Editor_GD { public static function supports_mime_type( $m ) { return "image/avif" !== $m && parent::supports_mime_type( $m ); } }' );
		return array( 'Ops_Editor' );
	} );
}
`);

// PHP used by the tests below.
const make = `
require_once ABSPATH.'wp-admin/includes/image.php';
$dir=wp_upload_dir()['path'];$M=\\OpenPlug\\Images\\META;
$draw=function($w,$h,$s=1){$i=imagecreatetruecolor($w,$h);for($x=0;$x<$w;$x+=6)for($y=0;$y<$h;$y+=6)imagefilledrectangle($i,$x,$y,$x+5,$y+5,imagecolorallocate($i,(int)(127+120*sin($x/90*$s)),(int)(127+120*cos($y/70*$s)),($x*$y*$s)%255));return $i;};
$noise=function($i){for($x=0;$x<imagesx($i);$x++)for($y=0;$y<imagesy($i);$y++){$c=imagecolorat($i,$x,$y);$n=mt_rand(-9,9);imagesetpixel($i,$x,$y,imagecolorallocate($i,max(0,min(255,($c>>16&255)+$n)),max(0,min(255,($c>>8&255)+$n)),max(0,min(255,($c&255)+$n))));}return $i;};
$photo=function($name,$w=900,$h=600,$s=1) use($dir,$draw){imagejpeg($draw($w,$h,$s),"$dir/$name",92);return "$dir/$name";};
$add=function($file,$sizes=true,$mime='image/jpeg'){$id=wp_insert_attachment(array('post_mime_type'=>$mime,'post_title'=>'x','post_status'=>'inherit'),$file);$s=getimagesize($file);wp_update_attachment_metadata($id,$sizes?wp_generate_attachment_metadata($id,$file):array('width'=>$s?$s[0]:1,'height'=>$s?$s[1]:1,'file'=>_wp_relative_upload_path($file),'sizes'=>array()));return $id;};
$convert=function($id){return \\OpenPlug\\Images\\convert($id);};
$copies=function($id) use($M){$m=get_post_meta($id,$M,true);return is_array($m)?$m['files']:null;};
$segment=function($file,$marker,$data){$b=file_get_contents($file);file_put_contents($file,substr($b,0,2)."\\xFF".$marker.pack('n',strlen($data)+2).$data.substr($b,2));return $file;};
`;
const run = (code) => php(make + code);
const guest = new Browser();
const page = async (html, id) => {
  const link = php(`return get_permalink(wp_insert_post(wp_slash(array('post_title'=>'P','post_status'=>'publish','post_content'=>${JSON.stringify(html).replaceAll('$', '\\$')}))));`);
  const { text } = await guest.open(link);
  return text.match(new RegExp(`<img[^>]*wp-image-${id}[^>]*>`))?.[0] ?? 'no image';
};
php(`\\OpenPlug\\Images\\settings()->update(array('format'=>'webp','auto'=>0));return 1;`);

try {
  // Files that are not ours.
  const others = run(`
    imagewebp($draw(300,200,3),"$dir/own.jpg.webp",90);$before=md5_file("$dir/own.jpg.webp");$own=$add($photo('own.jpg'),false);$convert($own);
    $a=$add($photo('same.jpg'),false);imagepng($noise($draw(500,400,2)),"$dir/same.png");$b=$add("$dir/same.png",false,'image/png');$convert($a);$convert($b);
    $two=array(is_file("$dir/same.jpg.webp"),is_file("$dir/same.png.webp"),@getimagesize("$dir/same.png.webp")[0]);wp_delete_attachment($a,true);$left=array(is_file("$dir/same.jpg.webp"),is_file("$dir/same.png.webp"));
    $out=get_temp_dir().'openplug-out';wp_mkdir_p($out);copy("$dir/same.png","$out/out.png");$o=$add("$out/out.png",false,'image/png');$convert($o);$outside=glob("$out/*.webp");array_map('unlink',glob("$out/*"));rmdir($out);wp_delete_attachment($o,true);
    file_put_contents("$dir/../victim.png.webp",'x');update_post_meta($b,$M,array('format'=>'webp','files'=>array('../victim.png','same.png')));wp_delete_attachment($b,true);
    return array('own'=>$before===md5_file("$dir/own.jpg.webp"),'list'=>$copies($own),'said'=>get_post_meta($own,$M,true)['failed'],'two'=>$two,'left'=>$left,'outside'=>$outside,'victim'=>unlink("$dir/../victim.png.webp"));`);
  check('a file already there with the name of a copy is not overwritten', others.own && others.list?.length === 0 && others.said.join() === 'own.jpg', JSON.stringify(others));
  check('photo.jpg and photo.png have two copies', others.two.join() === 'true,true,500' && others.left.join() === 'false,true', JSON.stringify(others));
  check('nothing written outside the uploads', others.outside.length === 0, others.outside);
  check('a list made on purpose does not delete elsewhere', others.victim);

  // Difficult pictures.
  const hard = run(`
    $r=array();
    $i=$noise($draw(600,400,2));imagetruecolortopalette($i,false,60);$t=imagecolorallocate($i,1,2,3);imagecolortransparent($i,$t);imagefilledrectangle($i,0,0,99,99,$t);imagepng($i,"$dir/palette.png");\\OpenPlug\\Images\\settings()->update(array('level'=>'custom','webp'=>40));$id=$add("$dir/palette.png",false,'image/png');$convert($id);
    $r['palette']=$copies($id);$w=@imagecreatefromwebp("$dir/palette.png.webp");$r['alpha']=$w?(imagecolorat($w,50,50)>>24)&127:-1;$r['solid']=$w?(imagecolorat($w,300,300)>>24)&127:-1;
    $i=$noise($draw(600,400,2));imagesavealpha($i,true);imagealphablending($i,false);imagefilledrectangle($i,0,0,99,99,imagecolorallocatealpha($i,0,0,0,127));imagepng($i,"$dir/alpha.png");$id=$add("$dir/alpha.png",false,'image/png');$convert($id);$w=@imagecreatefromwebp("$dir/alpha.png.webp");$r['alpha2']=$w?(imagecolorat($w,50,50)>>24)&127:-1;\\OpenPlug\\Images\\settings()->update(array('level'=>'balanced','webp'=>82));
    imagepng($noise($draw(500,400)),"$dir/moves.png");$b=file_get_contents("$dir/moves.png");$c='acTL'.pack('NN',2,0);file_put_contents("$dir/moves.png",substr($b,0,33).pack('N',8).$c.pack('N',crc32($c)).substr($b,33));$id=$add("$dir/moves.png",false,'image/png');$convert($id);$r['moves']=$copies($id);
    rename(WP_CONTENT_DIR.'/uploads/cmyk-source.jpg',"$dir/cmyk.jpg");$id=$add("$dir/cmyk.jpg",false);$convert($id);$r['cmyk']=$copies($id);
    $id=$add($segment($photo('wide.jpg'),"\\xE2","ICC_PROFILE\\0\\1\\1".str_repeat("\\0",120).'Display P3'),false);$convert($id);$r['wide']=$copies($id);$r['kept']=is_file("$dir/wide.jpg.webp")&&strpos(file_get_contents("$dir/wide.jpg.webp"),'ICCP')!==false;
    $id=$add($segment($photo('srgb.jpg'),"\\xE2","ICC_PROFILE\\0\\1\\1".str_repeat("\\0",120).'sRGB IEC61966-2.1'),false);$convert($id);$r['srgb']=$copies($id);
    $id=$add($segment($photo('turn.jpg'),"\\xE1","Exif\\0\\0MM\\0\\x2A\\0\\0\\0\\x08\\0\\1\\1\\x12\\0\\3\\0\\0\\0\\1\\0\\6\\0\\0\\0\\0\\0\\0"),false);$convert($id);$s=@getimagesize("$dir/turn.jpg.webp");$r['turn']=$s?$s[0].'x'.$s[1]:0;
    $photo('cut.jpg');file_put_contents("$dir/cut.jpg",substr(file_get_contents("$dir/cut.jpg"),0,9000));$r['cut']=$convert($add("$dir/cut.jpg",false))!==null;
    file_put_contents("$dir/text.jpg",str_repeat('not a picture ',900));$id=$add("$dir/text.jpg",false);$convert($id);$r['text']=$copies($id);
    $big=function($w,$h) use($dir){$z=function($t,$d){return pack('N',strlen($d)).$t.$d.pack('N',crc32($t.$d));};return "\\x89PNG\\r\\n\\x1a\\n".$z('IHDR',pack('NN',$w,$h)."\\x08\\2\\0\\0\\0").$z('IDAT',gzcompress(str_repeat("\\0",1000000))).$z('IEND','');};file_put_contents("$dir/bomb.png",$big(15000,9000));$id=$add("$dir/bomb.png",false,'image/png');ini_set('memory_limit','256M');$convert($id);$r['bomb']=get_post_meta($id,$M,true);
    $r['tidy']=glob("$dir/*openplug*");
    return $r;`);
  check('PNG with few colors, transparency kept', hard.palette.length === 1 && hard.alpha > 100 && hard.solid < 20, JSON.stringify(hard));
  check('PNG with transparency', hard.alpha2 > 100, hard.alpha2);
  check('animated PNG left alone', hard.moves?.length === 0, hard.moves);
  check('CMYK left alone', hard.cmyk?.length === 0, hard.cmyk);
  check('colors of a wide profile are not lost', hard.wide?.length === 0 || hard.kept, JSON.stringify([hard.wide, hard.kept]));
  check('sRGB is converted', hard.srgb?.length === 1, hard.srgb);
  check('turned the way the original says', hard.turn === '600x900', hard.turn);
  check('broken pictures', hard.cut && hard.text?.length === 0 && hard.bomb.files.length === 0 && hard.bomb.failed.join() === 'bomb.png' && hard.tidy.length === 0, JSON.stringify(hard));

  // Quality.
  const quality = run(`$id=$add($photo('quality.jpg'),false);$r=array();foreach(array(30,95) as $q){\\OpenPlug\\Images\\settings()->update(array('level'=>'custom','webp'=>$q));\\OpenPlug\\Images\\delete_copies($id);$convert($id);clearstatcache();$r[]=(int)@filesize("$dir/quality.jpg.webp");}\\OpenPlug\\Images\\settings()->update(array('level'=>'balanced','webp'=>82));return $r;`);
  check('the quality in the settings is used', quality[0] > 0 && (quality[1] === 0 || quality[1] > quality[0] * 1.5), quality);

  // Pictures that change.
  const changed = run(`
    $r=array();$r['accent']=$add($photo('perché è così.jpg'));$convert($r['accent']);
    $r['replaced']=$add($photo('replaced.jpg'));$convert($r['replaced']);
    $r['lost']=$add($photo('lost.jpg'));$convert($r['lost']);unlink("$dir/lost.jpg.webp");
    $r['html']=array();foreach(array('accent','replaced','lost') as $k)$r['html'][$k]='<img class="wp-image-'.$r[$k].'" src="'.wp_get_attachment_url($r[$k]).'">';
    $photo('replaced.jpg',900,600,5);
    $r['url']=wp_get_attachment_url($r['accent']);$r['dir']=$dir;return $r;`);
  let img = await page(changed.html.accent, changed.accent);
  let src = img.match(/src="([^"]+)"/)?.[1] ?? '';
  check('names with accents and spaces', src.endsWith('.jpg.webp') && (await guest.open(src)).status === 200, img);
  img = await page(changed.html.replaced, changed.replaced);
  check('a picture replaced with the same name is shown at once', img.includes('replaced.jpg"'), img);
  img = await page(changed.html.lost, changed.lost);
  check('a missing copy is not shown', img.includes('lost.jpg"'), img);
  img = await page(changed.html.accent.replace(/src="[^"]+\/uploads/, 'src="https://other.example/wp-content/uploads'), changed.accent);
  check('pictures of other sites are not touched', / src="https:\/\/other\.example[^"]+\.jpg"/.test(img), img);
  img = await page(changed.html.accent.replace(/uploads\/\d+\/\d+/, 'uploads/1999/01'), changed.accent);
  check('nor those of other folders', !img.includes('.webp'), img);
  img = await page(changed.html.accent.replace(url, ''), changed.accent);
  check('addresses without the domain', img.includes('.jpg.webp'), img);
  const field = run(`$id=$add($photo('sent.jpg'));$convert($id);$s=\\OpenPlug\\Images\\settings();$was=$s->get('everywhere');$s->update(array('everywhere'=>1));return array(wp_get_attachment_url($id),$was);`);
  const sent = (await guest.open(php(`return get_permalink(wp_insert_post(wp_slash(array('post_title'=>'P','post_status'=>'publish','post_content'=>'<!-- wp:html --><p id="sent"><input name="a" value="${field[0]}"><button value="${field[0]}">b</button><input type="image" src="${field[0]}"></p><!-- /wp:html -->'))));`))).text.match(/<p id="sent">.*?<\/p>/s)?.[0] ?? '';
  run(`\\OpenPlug\\Images\\settings()->update(array('everywhere'=>${Number(field[1])}));return 1;`);
  check('what a form sends is the picture, not its copy', (sent.match(/value="[^"]+\.jpg"/g) ?? []).length === 2 && /src="[^"]+\.jpg\.webp"/.test(sent), sent);
  const mail = (await guest.open(`/?ops_mail=${changed.accent}`)).text;
  check('emails keep the original pictures', /MAIL<img[^>]+\.jpg/.test(mail) && !mail.includes('.webp') && mail.includes('END'), mail.slice(0, 500));

  const edited = run(`
    require_once ABSPATH.'wp-admin/includes/image-edit.php';$r=array();
    add_image_size('ops',333,222,true);$id=$add($photo('regen.jpg'));$convert($id);$r['before']=glob("$dir/regen*-333x222.jpg.webp");
    remove_image_size('ops');foreach(glob("$dir/regen-*.jpg") as $f)unlink($f);wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,get_attached_file($id)));$convert($id);
    $r['orphans']=array_values(array_filter(glob("$dir/regen*.webp"),function($f){return !is_file(substr($f,0,-5));}));
    $id=$add($photo('edit.jpg'));$convert($id);$_REQUEST=$_POST=$_GET=array('target'=>'all','history'=>wp_slash('[{"r":90}]'),'do'=>'save','context'=>'');wp_save_image($id);
    $r['main']=basename(get_attached_file($id));$r['listed']=$copies($id);$r['planned']=$convert($id)!==null;$r['after']=$copies($id);
    wp_delete_attachment($id,true);$r['left']=glob("$dir/edit*");
    $id=$add($photo('moved.jpg'));$convert($id);wp_mkdir_p("$dir/new");foreach(glob("$dir/moved*.jpg") as $f)rename($f,"$dir/new/".basename($f));update_attached_file($id,"$dir/new/moved.jpg");$r['moved']=glob("$dir/moved*");wp_delete_attachment($id,true);@rmdir("$dir/new");
    $f=$photo('twin.jpg');$a=$add($f);$b=$add($f);$convert($a);$convert($b);$keep=function($f){return substr($f,-4)==='.jpg'?'':$f;};add_filter('wp_delete_file',$keep);wp_delete_attachment($b,true);remove_filter('wp_delete_file',$keep);$r['twin']=count($copies($a))>0&&is_file("$dir/twin.jpg.webp");$c=$add($f);\\OpenPlug\\Images\\delete_copies($c);wp_delete_attachment($a,true);$r['twins']=glob("$dir/twin*.webp");
    return $r;`);
  check('new sizes leave no copies of the old ones', edited.before.length === 1 && edited.orphans.length === 0, JSON.stringify(edited));
  check('an edited picture gets new copies, and all go away with it', edited.main !== 'edit.jpg' && edited.after?.includes(edited.main) && edited.left.length === 0, JSON.stringify(edited));
  check('a picture moved elsewhere leaves nothing behind', edited.moved.length === 0, edited.moved);
  check('a file shared by two pictures keeps its copies until the last one', edited.twin && edited.twins.length === 0, JSON.stringify([edited.twin, edited.twins]));

  const during = run(`$id=$add($photo('during.jpg'));$once=true;$f=function($v) use(&$once,$id,$photo){if($once){$once=false;$photo('during-e1.jpg',900,600,4);update_attached_file($id,dirname(get_attached_file($id)).'/during-e1.jpg');wp_update_attachment_metadata($id,array('file'=>'x','sizes'=>array()));}return $v;};add_filter('image_save_progressive',$f);$convert($id);remove_filter('image_save_progressive',$f);$r=array(get_post_meta($id,\\OpenPlug\\Images\\PLANNED,true));$convert($id);$r[]=$copies($id);$r[]=array_map('basename',glob("$dir/during*.webp"));$r[]=get_post_meta($id,\\OpenPlug\\Images\\PLANNED,true);array_map('unlink',glob("$dir/during*.jpg"));return $r;`);
  check('a picture edited during its conversion is converted again', during[0] === '1' && during[1].join() === 'during-e1.jpg' && during[2].join() === 'during-e1.jpg.webp' && during[3] === '', JSON.stringify(during));

  // PHP stops in the middle.
  const stopped = run(`$id=$add($photo('stop.jpg'));return $id;`);
  try {
    wp('eval', `$n=0;add_filter('image_save_progressive',function($v) use(&$n){if(++$n===3)exit;return $v;});\\OpenPlug\\Images\\convert(${stopped});`);
  } catch { /* It must stop. */ }
  const resumed = run(`require_once WP_PLUGIN_DIR.'/openplug-images/includes/admin.php';$r=array('waiting'=>in_array(${stopped},\\OpenPlug\\Images\\waiting(1000),true),'some'=>count((array)$copies(${stopped})));$r['orphans']=count(glob("$dir/stop*.webp"))-$r['some'];$convert(${stopped});$r['all']=count($copies(${stopped}));$r['of']=count(\\OpenPlug\\Images\\files(${stopped}));$r['still']=in_array(${stopped},\\OpenPlug\\Images\\waiting(1000),true);$r['tidy']=glob("$dir/stop*openplug*");return $r;`);
  check('a conversion that stops goes on from there', resumed.waiting && resumed.some === 2 && resumed.orphans <= 1 && resumed.all >= resumed.of - 1 && !resumed.still && resumed.tidy.length === 0, JSON.stringify(resumed));

  // The server loses the format chosen before.
  const admin = new Browser();
  await admin.login();
  run(`$add($photo('last.jpg'),false);update_option('ops_no_avif',1);\\OpenPlug\\Images\\settings()->update(array('format'=>'avif'));return 1;`);
  const library = (await admin.open('/wp-admin/admin.php?page=openplug-images')).text;
  const job = JSON.parse(library.match(/data-openplug-images="([^"]*)"/)[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&'));
  let answer;
  for (let n = 0; n < 3 && answer?.data?.state !== 'none'; n++) answer = JSON.parse((await admin.post(job.url, { action: 'openplug_images_state', _ajax_nonce: job.nonce, work: 1 })).text);
  check('a format this server cannot write does not go on forever', answer.data.state === 'none', JSON.stringify(answer));
  run(`delete_option('ops_no_avif');\\OpenPlug\\Images\\settings()->update(array('format'=>'webp'));return 1;`);

  // One at a time, in the background, and pages kept by a cache.
  const planned = run(`\\OpenPlug\\Images\\settings()->update(array('auto'=>1));$r=array('ids'=>array($add($photo('late1.jpg')),$add($photo('late2.jpg'))));$r['next']=(bool)wp_next_scheduled('openplug_images_queue');$r['none']=$copies($r['ids'][0]);return $r;`);
  check('new pictures are planned, not converted during the upload', planned.next && planned.none === null, JSON.stringify(planned));
  const translated = run(`$a=${planned.ids[0]};$b=wp_insert_post(array('post_type'=>'attachment','post_status'=>'inherit','post_mime_type'=>'image/jpeg','post_title'=>'x'));add_post_meta($b,'_wp_attachment_metadata',wp_get_attachment_metadata($a));add_post_meta($b,'_wp_attached_file',get_post_meta($a,'_wp_attached_file',true));$r=get_post_meta($b,\\OpenPlug\\Images\\PLANNED,true);global $wpdb;$wpdb->delete($wpdb->posts,array('ID'=>$b));$wpdb->delete($wpdb->postmeta,array('post_id'=>$b));return $r;`);
  check('the translation of a picture is planned too', translated === '1', translated);
  const other = wpAsync('eval', '\\OpenPlug\\Images\\lock();sleep(6);');
  await new Promise((r) => setTimeout(r, 3000));
  const busy = run(`$r=$convert(${planned.ids[0]});do_action('openplug_images_queue');return array($r,$copies(${planned.ids[0]}),(bool)wp_next_scheduled('openplug_images_queue'));`);
  await other;
  check('two conversions never work together', busy[0] === null && (busy[2] || busy[1]?.length > 1), JSON.stringify(busy));
  const done = run(`wp_clear_scheduled_hook('openplug_images_queue');do_action('openplug_images_queue');return array(count((array)$copies(${planned.ids[0]})),count((array)$copies(${planned.ids[1]})),wp_next_scheduled('openplug_images_queue'),wp_get_attachment_url(${planned.ids[0]}));`);
  check('the background job converts all of them, then rests', done[0] > 1 && done[1] > 1 && done[2] === false, JSON.stringify(done));
  php(`\\OpenPlug\\Images\\delete_copies(${planned.ids[0]});return 1;`);
  const gone = await guest.open(`${done[3]}.webp?x=1`);
  check('a copy that is gone leads to the original', gone.status === 302 && gone.to.endsWith('late1.jpg'), [gone.status, gone.to]);
  check('and nothing else does', (await Promise.all(['/none.jpg.webp', '/../../../wp-config.php.webp', '/%2e%2e/%2e%2e/wp-config.jpg.webp', '/%00.jpg.webp'].map((name) => guest.open(done[3].replace('/late1.jpg', name))))).every((r) => r.status !== 302 && r.status !== 500));
  const list = (await admin.open('/wp-admin/upload.php?mode=list')).text;
  const nonce = list.match(/id="_wpnonce" name="_wpnonce" value="(\w+)"/)[1];
  const bulk = await admin.open(`/wp-admin/upload.php?mode=list&action=openplug_images&_wpnonce=${nonce}&media[]=${planned.ids[0]}`);
  check('bulk action', /openplug_converted=1/.test(bulk.to) && run(`return $copies(${planned.ids[0]});`).length > 1 && /1 picture converted\./.test((await admin.open(`/wp-admin/${bulk.to}`)).text), bulk.to);
  const imported = run(`$id=$add($photo('import.jpg'),false);\\OpenPlug\\Images\\delete_copies($id);update_post_meta($id,$M,array('format'=>'"><script>','files'=>'x'));$x=\\OpenPlug\\Images\\copies($id);update_post_meta($id,$M,array('format'=>'webp','files'=>array(array(1),'import.jpg'),'bytes'=>'x','doing'=>array(1)));$n=$convert($id);return array($x,$n>0,$copies($id));`);
  check('a broken list from an import is made again', imported[0] === null && imported[1] && imported[2].join() === 'import.jpg', JSON.stringify(imported));
} finally {
  rmSync(helper, { force: true });
  try { rmdirSync(must); } catch { /* Not ours alone. */ }
  php(`delete_option('ops_no_avif');\\OpenPlug\\Images\\settings()->update(array('format'=>'webp','auto'=>1));foreach(get_posts(array('post_type'=>'attachment','post_status'=>'any','title'=>'x','numberposts'=>-1,'fields'=>'ids')) as $id)wp_delete_attachment($id,true);array_map('unlink',array_filter(array(wp_upload_dir()['path'].'/own.jpg.webp'),'is_file'));wp_clear_scheduled_hook('openplug_images_queue');return 1;`);
}
