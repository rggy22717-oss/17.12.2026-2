<?php
$src=file_get_contents(__DIR__.'/../plugin/cms-backup-lab.php');
$need=['register_activation_hook','admin_post_cmsbl_create','dump_db','ZipArchive','backup-manifest.json','cmsbl_restore','manage_options','check_admin_referer'];
foreach($need as $n) if(strpos($src,$n)===false){fwrite(STDERR,"FAIL: $n\n");exit(1);}
exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg(__DIR__.'/../plugin/cms-backup-lab.php').' 2>&1',$out,$code);
if($code!==0){fwrite(STDERR,implode("\n",$out));exit(1);}
echo "PASS: feature markers found\n".implode("\n",$out)."\n";
