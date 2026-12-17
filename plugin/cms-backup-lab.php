<?php
/**
 * Plugin Name: CMS Backup Lab
 * Description: Учебное резервное копирование WordPress: полная копия, файлы, база данных, проверка и тестовое восстановление.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */
if (!defined('ABSPATH')) { exit; }
final class CMS_Backup_Lab {
 const CRON='cmsbl_daily_backup';
 public static function init() {
  add_management_page('CMS Backup Lab','CMS Backup Lab','manage_options','cms-backup-lab',[self::class,'page']);
  add_action('admin_post_cmsbl_create',[self::class,'create_action']);
  add_action('admin_post_cmsbl_verify',[self::class,'verify_action']);
  add_action('admin_post_cmsbl_restore',[self::class,'restore_action']);
  add_action(self::CRON,[self::class,'scheduled']);
 }
 public static function activate() { self::dir(); if(!wp_next_scheduled(self::CRON)) wp_schedule_event(time()+HOUR_IN_SECONDS,'daily',self::CRON); }
 public static function deactivate() { $t=wp_next_scheduled(self::CRON); if($t) wp_unschedule_event($t,self::CRON); }
 private static function dir() {
  $d=defined('CMSBL_BACKUP_DIR')?CMSBL_BACKUP_DIR:dirname(rtrim(ABSPATH,'/\\')).'/cms-private-backups';
  if(!is_dir($d)&&!wp_mkdir_p($d)) throw new RuntimeException('Не удалось создать каталог копий.');
  if(!is_writable($d)) throw new RuntimeException('Нет прав записи в каталог копий.');
  if(!file_exists($d.'/.htaccess')) @file_put_contents($d.'/.htaccess',"Require all denied\nDeny from all\n");
  if(!file_exists($d.'/index.php')) @file_put_contents($d.'/index.php',"<?php http_response_code(404); exit;");
  return rtrim($d,'/\\');
 }
 private static function notice($m,$type='success') { set_transient('cmsbl_notice_'.get_current_user_id(),['m'=>$m,'t'=>$type],90); }
 private static function back() { wp_safe_redirect(admin_url('tools.php?page=cms-backup-lab')); exit; }
 public static function page() {
  if(!current_user_can('manage_options')) wp_die('Недостаточно прав.');
  $key='cmsbl_notice_'.get_current_user_id(); $msg=get_transient($key); delete_transient($key);
  $archives=glob(self::dir().'/wordpress-*.zip')?:[];
  usort($archives,fn($a,$b)=>filemtime($b)<=>filemtime($a));
  echo '<div class="wrap"><h1>CMS Backup Lab</h1><p>Резервное копирование учебного WordPress-сайта.</p>';
  if($msg) echo '<div class="notice notice-'.esc_attr($msg['t']).'"><p>'.esc_html($msg['m']).'</p></div>';
  echo '<h2>Создание копии</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cmsbl_create">';
  wp_nonce_field('cmsbl_create');
  echo '<select name="mode"><option value="full">Полная: файлы + БД</option><option value="database">Только база данных</option><option value="files">Только файлы</option></select> ';
  submit_button('Создать архив','primary','submit',false); echo '</form><h2>Архивы</h2>';
  if(!$archives) echo '<p>Архивов пока нет.</p>';
  foreach($archives as $f) {
   $b=basename($f); echo '<p><code>'.esc_html($b).'</code> — '.esc_html(size_format(filesize($f))).' ';
   foreach(['cmsbl_verify'=>'Проверить','cmsbl_restore'=>'Тест восстановления'] as $a=>$label) {
    echo '<form style="display:inline" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr($a).'"><input type="hidden" name="archive" value="'.esc_attr($b).'">';
    wp_nonce_field($a.'_'.$b); echo '<button class="button">'.esc_html($label).'</button></form> ';
   } echo '</p>';
  }
  echo '<h2>Параметры</h2><p>Ежедневная полная копия через WP-Cron; хранение 14 последних архивов. Для гарантированного расписания настройте системный cron. Требуется PHP ZipArchive. Тест восстановления не перезаписывает действующий сайт.</p></div>';
 }
 public static function create_action() {
  if(!current_user_can('manage_options')) wp_die('Недостаточно прав.'); check_admin_referer('cmsbl_create');
  try { $p=self::make(sanitize_key($_POST['mode']??'full')); self::notice('Архив создан: '.basename($p)); }
  catch(Throwable $e) { self::notice('Ошибка: '.$e->getMessage(),'error'); } self::back();
 }
 public static function scheduled() { try { self::make('full'); } catch(Throwable $e) { error_log('[CMS Backup Lab] '.$e->getMessage()); } }
 private static function make($mode) {
  if(!in_array($mode,['full','database','files'],true)) throw new RuntimeException('Недопустимый режим.');
  if(!class_exists('ZipArchive')) throw new RuntimeException('Не установлено расширение PHP ZipArchive.');
  $d=self::dir(); $path=$d.'/wordpress-'.$mode.'-'.gmdate('Ymd-His').'.zip'; $z=new ZipArchive();
  if($z->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true) throw new RuntimeException('Не удалось создать ZIP.');
  $manifest=['tool'=>'CMS Backup Lab','version'=>'1.0.0','mode'=>$mode,'created_utc'=>gmdate('c'),'site'=>site_url(),'contains'=>[]]; $tmp=null;
  try {
   if($mode==='full'||$mode==='database') {
    $tmp=wp_tempnam('cmsbl.sql'); self::dump_db($tmp);
    if(!$z->addFile($tmp,'database/database.sql')) throw new RuntimeException('Не удалось добавить SQL.');
    $manifest['contains'][]='database/database.sql';
   }
   if($mode==='full'||$mode==='files') {
    $root=realpath(ABSPATH); $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
    foreach($it as $f) {
     if(!$f->isFile()||$f->isLink()) continue; $real=$f->getRealPath();
     if(!$real||strpos($real,$root.DIRECTORY_SEPARATOR)!==0) continue;
     $rel=substr($real,strlen($root)+1); $parts=explode(DIRECTORY_SEPARATOR,$rel);
     if(array_intersect($parts,['.git','node_modules','cache','upgrade','backups'])) continue;
     if(!$z->addFile($real,'site-files/'.str_replace(DIRECTORY_SEPARATOR,'/',$rel))) throw new RuntimeException('Ошибка добавления файла.');
    }
    foreach([ABSPATH.'wp-config.php',dirname(rtrim(ABSPATH,'/\\')).'/wp-config.php'] as $cfg) {
     if(is_file($cfg)&&is_readable($cfg)) { $z->addFile($cfg,'site-config/wp-config.php'); $manifest['contains'][]='site-config/wp-config.php'; break; }
    }
    $manifest['contains'][]='site-files/';
   }
   if(!$z->addFromString('backup-manifest.json',wp_json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))) throw new RuntimeException('Ошибка манифеста.');
   if(!$z->close()) throw new RuntimeException('Ошибка закрытия ZIP.');
   if($tmp&&is_file($tmp)) unlink($tmp); if(!is_file($path)||filesize($path)<100) throw new RuntimeException('Архив пуст.');
   $all=glob($d.'/wordpress-*.zip')?:[]; usort($all,fn($a,$b)=>filemtime($b)<=>filemtime($a));
   foreach(array_slice($all,14) as $old) @unlink($old); return $path;
  } catch(Throwable $e) { $z->close(); if($tmp&&is_file($tmp)) unlink($tmp); if(is_file($path)) unlink($path); throw $e; }
 }
 private static function dump_db($file) {
  global $wpdb; $h=fopen($file,'wb'); if(!$h) throw new RuntimeException('Не удалось создать SQL.');
  try {
   fwrite($h,"-- CMS Backup Lab SQL export\nSET FOREIGN_KEY_CHECKS=0;\n");
   $tables=$wpdb->get_col('SHOW TABLES'); if(!$tables) throw new RuntimeException('Список таблиц БД пуст или недоступен.');
   foreach($tables as $t) {
    $q=str_replace('`','``',$t); $create=$wpdb->get_row("SHOW CREATE TABLE `$q`",ARRAY_N);
    if(empty($create[1])) throw new RuntimeException('Не удалось прочитать структуру таблицы.');
    fwrite($h,"\nDROP TABLE IF EXISTS `$q`;\n".$create[1].";\n");
    $rows=$wpdb->get_results("SELECT * FROM `$q`",ARRAY_A);
    foreach($rows as $row) {
     $cols=array_map(fn($c)=>'`'.str_replace('`','``',$c).'`',array_keys($row));
     $vals=array_map(fn($v)=>$v===null?'NULL':"'".$wpdb->_real_escape((string)$v)."'",array_values($row));
     fwrite($h,'INSERT INTO `'.$q.'` ('.implode(',',$cols).') VALUES ('.implode(',',$vals).");\n");
    }
   }
   fwrite($h,"SET FOREIGN_KEY_CHECKS=1;\n");
  } finally { fclose($h); }
 }
 private static function requested_archive() {
  $name=sanitize_file_name(wp_unslash($_POST['archive']??''));
  if(!preg_match('/^wordpress-(full|database|files)-[0-9-]+\.zip$/',$name)) throw new RuntimeException('Недопустимое имя архива.');
  $p=self::dir().'/'.$name; if(!is_file($p)) throw new RuntimeException('Архив не найден.'); return $p;
 }
 public static function verify_action() {
  if(!current_user_can('manage_options')) wp_die('Недостаточно прав.');
  $name=sanitize_file_name(wp_unslash($_POST['archive']??'')); check_admin_referer('cmsbl_verify_'.$name);
  try { $p=self::requested_archive(); $z=new ZipArchive(); if($z->open($p,ZipArchive::CHECKCONS)!==true) throw new RuntimeException('ZIP повреждён.');
   $m=$z->getFromName('backup-manifest.json'); $z->close(); if(!$m||!json_decode($m,true)) throw new RuntimeException('Манифест отсутствует или повреждён.');
   self::notice('Проверка ZIP и манифеста пройдена.');
  } catch(Throwable $e) { self::notice('Проверка не пройдена: '.$e->getMessage(),'error'); } self::back();
 }
 public static function restore_action() {
  if(!current_user_can('manage_options')) wp_die('Недостаточно прав.');
  $name=sanitize_file_name(wp_unslash($_POST['archive']??'')); check_admin_referer('cmsbl_restore_'.$name);
  try {
   $p=self::requested_archive(); $z=new ZipArchive(); if($z->open($p,ZipArchive::CHECKCONS)!==true) throw new RuntimeException('ZIP не открывается.');
   $target=self::dir().'/restore-tests/'.pathinfo($name,PATHINFO_FILENAME); if(!wp_mkdir_p($target)) throw new RuntimeException('Не удалось создать каталог проверки.');
   for($i=0;$i<$z->numFiles;$i++) {
    $entry=$z->getNameIndex($i);
    if(!$entry||str_contains($entry,'\\')||str_starts_with($entry,'/')||preg_match('~(^|/)\.\.(/|$)~',$entry)) { $z->close(); throw new RuntimeException('Небезопасный путь в архиве.'); }
    if(str_ends_with($entry,'/')) continue; $dest=$target.'/'.$entry; $parent=dirname($dest);
    if(!is_dir($parent)&&!wp_mkdir_p($parent)) { $z->close(); throw new RuntimeException('Ошибка каталога извлечения.'); }
    $in=$z->getStream($entry); $out=fopen($dest,'wb');
    if(!$in||!$out) { if($in) fclose($in); if($out) fclose($out); $z->close(); throw new RuntimeException('Ошибка извлечения файла.'); }
    stream_copy_to_stream($in,$out); fclose($in); fclose($out);
   }
   $z->close(); $m=json_decode((string)@file_get_contents($target.'/backup-manifest.json'),true);
   if(!$m||empty($m['mode'])) throw new RuntimeException('Манифест после извлечения не найден.');
   if(in_array($m['mode'],['full','database'],true)&&!is_file($target.'/database/database.sql')) throw new RuntimeException('Нет SQL-дампа.');
   if(in_array($m['mode'],['full','files'],true)&&!is_dir($target.'/site-files')) throw new RuntimeException('Нет файлов сайта.');
   self::notice('Тест извлечения пройден. Рабочий сайт не изменялся.');
  } catch(Throwable $e) { self::notice('Тест не пройден: '.$e->getMessage(),'error'); } self::back();
 }
}
register_activation_hook(__FILE__,[CMS_Backup_Lab::class,'activate']);
register_deactivation_hook(__FILE__,[CMS_Backup_Lab::class,'deactivate']);
CMS_Backup_Lab::init();
