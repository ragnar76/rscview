<?php

include('vars.php');

error_reporting(E_ALL & ~E_WARNING);
ini_set("display_errors", 0);

echo "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\"\n";
echo "          \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n";
echo "<html xml:lang=\"en\" lang=\"en\" xmlns=\"http://www.w3.org/1999/xhtml\">\n";
echo "<head>\n";
echo "<meta http-equiv=\"content-type\" content=\"text/html;charset=UTF-8\" />\n";
echo "<pre>\n";

$top = getcwd();

define('MAX_PO_FILES', 5);
define('MAX_PO_SIZE', 512 * 1024);
# minimum time between two complete rebuilds
define('REBUILD_INTERVAL', 600);

function fail($msg)
{
	echo "Error: " . htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
	echo "</pre>\n</body>\n</html>\n";
	exit;
}

# only one run at a time; the lock is released when the script ends
$lock = fopen('tmp/.update.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
{
	fail('another update is currently running, please try again later');
}

$uploads = array();
if ($_SERVER['REQUEST_METHOD'] == 'POST')
{
	if (!isset($_FILES['files']['name']) || !is_array($_FILES['files']['name']))
		fail('no file uploaded');
	if (count($_FILES['files']['name']) > MAX_PO_FILES)
		fail('too many files');
	foreach ($_FILES['files']['error'] as $key => $error)
	{
		$tmp_name = $_FILES['files']['tmp_name'][$key];
		$po = basename($_FILES['files']['name'][$key]);
		if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp_name))
			fail('file upload failed');
		# the name ends up in file names, shell commands and PHP files
		if (!preg_match('/^([a-z]{2,3}(_[A-Za-z]{2,4})?)\.po$/D', $po, $matches))
			fail("invalid file name '$po', expected something like de.po or cs_km.po");
		if (filesize($tmp_name) > MAX_PO_SIZE)
			fail("$po is too large");
		if (strpos(file_get_contents($tmp_name), '<?') !== false)
			fail("$po contains '<?', which is not allowed");
		$uploads[$matches[1]] = $tmp_name;
	}
}
else if ($_SERVER['REQUEST_METHOD'] == 'GET')
{
	if (is_file('tmp/.last_update') && time() - filemtime('tmp/.last_update') < REBUILD_INTERVAL)
		fail('the images were updated only a few minutes ago, please try again later');
	touch('tmp/.last_update');
}

$log = fopen('update.log', 'a');
$currdate = date('Y-m-d H:i:s');
fprintf($log, "%s: start update\n", $currdate);
fclose($log);

$github = 'https://raw.githubusercontent.com/emutos/emutos/refs/heads/master/';

function log_output($str)
{
	global $log;
	fputs($log, $str);
	return $str;
}

# run a command and show its output, without letting it inject HTML
function run($cmd)
{
	$output = (string)shell_exec("timeout 120 $cmd 2>&1");
	echo htmlspecialchars($output, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

# pngout*.php will be executed by the web server, it must not contain any code
function check_generated()
{
	foreach (glob('pngout*.php') as $file)
	{
		if (strpos(file_get_contents($file), '<?') !== false)
		{
			unlink($file);
			echo "<span style=\"color:red\">$file contains code, discarded</span>\n";
		}
	}
}

function gen_images($lang, $dir, $genlist)
{
	global $languages;
	global $top;
	
	echo "generating images for $lang\n";
	$rscview = escapeshellarg("$top/rscview") . " --lang " . escapeshellarg($lang);
	$cmd = "$rscview --podir . --timestamps --quote-html";
	$pnglist = "";
	if ($genlist)
	{
		$cmd .= " --create-pnglist pnglist.php";
		$pnglist = " pnglist*.php";
	}
	$cmd .= " --report-po --report-rsc --html-dir . --imagemap";
	run($cmd . " --create-html pngout.php desktop.rsc");
	if ($genlist)
		$cmd .= " --create-pnglist pnglist_3d.php";
	run($cmd . " --3d --create-html pngout_3d.php desktop.rsc");
	$trans = $languages[$lang];
	$stat = stat($dir);
	if (!$stat)
	{
		echo "creating directory for new language $lang\n";
		mkdir($dir);
		mkdir("$dir/aes");
	}
	check_generated();
	run("rm -f " . escapeshellarg($dir) . "/*.png");
	run("mv *.png pngout*.php" . $pnglist . " " . escapeshellarg($dir));
	
	$cmd = "$rscview --podir . --timestamps --quote-html --create-html pngout.php";
	if ($genlist)
		$cmd .= " --create-pnglist pnglist.php";
	$cmd .= " --html-dir aes --imagemap";
	run($cmd . " --report-rsc --create-html pngout.php gem.rsc");
	if ($genlist)
		$cmd .= " --create-pnglist pnglist_3d.php";
	run($cmd . " --3d --create-html pngout_3d.php gem.rsc");
	$dir .= "/aes";
	check_generated();
	run("rm -f " . escapeshellarg($dir) . "/*.png");
	run("mv *.png pngout*.php" . $pnglist . " " . escapeshellarg($dir));
	echo "\n";
}

function emutos_download($remotefile, $localfile, $must_exist = true)
{
	global $github;
	echo "getting $remotefile\n";
	$context = stream_context_create(array(
		'http' => array('header' => "User-Agent: rscview-update\r\n")
	));
	$rsc = file_get_contents($github . $remotefile, false, $context);
	if (!$rsc)
	{
		if ($must_exist)
			echo "<span style=\"color:red\"";
		echo "downloading $remotefile failed";
		if ($must_exist)
			echo "</span>";
		echo "\n";
	} else
	{
		if (file_put_contents($localfile, $rsc) === false)
		{
			echo "<span style=\"color:red\">error creating $localfile</span>\n";
		}
	}
}


if ($_SERVER['REQUEST_METHOD'] == 'POST')
{
	# po-files to be tested have been uploaded. Work in a private directory,
	# so that they cannot overwrite the official translations in tmp/
	$work = 'tmp/test-' . bin2hex(random_bytes(8));
	if (!mkdir($work))
		fail('cannot create working directory');
	register_shutdown_function(function ($dir) {
		foreach (glob("$dir/*") as $file)
			unlink($file);
		rmdir($dir);
	}, "$top/$work");

	foreach (array('LINGUAS', 'desktop.rsc', 'desktop.def', 'gem.rsc', 'gem.def') as $file)
	{
		# the .def files only provide object names and are optional
		if (substr($file, -4) == '.def' && !is_file("tmp/$file"))
			continue;
		if (!copy("tmp/$file", "$work/$file"))
			fail("tmp/$file is missing, run 'Update from GitHub' first");
	}
	foreach ($uploads as $lang => $tmp_name)
	{
		if (!move_uploaded_file($tmp_name, "$work/$lang.po"))
			fail('file upload failed');
	}
	chdir($work);

	read_linguas('LINGUAS', 1);
	$out = fopen('../../tests/LINGUAS', 'w');
	foreach (array_keys($uploads) as $lang)
	{
		$charset = '';
		foreach ($linguas as $lingua)
		{
			if ($lingua['lang'] == $lang)
			{
				$charset = $lingua['charset'];
				break;
			}
		}
		if ($charset == '')
		{
			if ($lang == 'pl' || $lang == 'hu')
			{
				$charset = 'latin2';
			} else if ($lang == 'tr')
			{
				$charset = 'latin5';
			} else
			{
				$charset = 'atarist';
			}
			echo "warning: unknown language $lang, using $charset as character set\n";
			$app = fopen('LINGUAS', 'a');
			fprintf($app, "$lang $charset\n");
			fclose($app);
		}
		fprintf($out, "$lang $charset\n");
	}
	fclose($out);

	foreach (array_keys($uploads) as $lang)
	{
		gen_images($lang, "../../tests/$lang", 0);
	}

	echo "</pre>\n";

	echo "<div style=\"text-align:center\">\n";
	echo "<p>\n";
	echo "<a href=\"tests/index.php\">View results</a>\n";
	echo "</p>\n";
	echo "</div>\n";
	
} else if ($_SERVER['REQUEST_METHOD'] == 'GET')
{
	# recreate all images for all languages
	$log = fopen('github.log', 'w');

	flush();
	ob_start("log_output");
	
	#
	# create new images in temporary directory,
	# to avoid leaving inconsistent, old images behind
	# just in case the rscview tool crashes
	#
	chdir('tmp');

	#
	# download needed files from master repo
	#
	if (!isset($_GET['download']) || $_GET['download'] != 0)
	{
		emutos_download('po/LINGUAS', 'LINGUAS', false);
		read_linguas('LINGUAS', 1);
		
		emutos_download('desk/desktop.rsc', 'desktop.rsc');
		emutos_download('desk/desktop.def', 'desktop.def');
		
		emutos_download('desk/icon.rsc', 'icon.rsc');
		emutos_download('desk/icon.def', 'icon.def');

		emutos_download('aes/gem.rsc', 'gem.rsc');
		emutos_download('aes/gem.def', 'gem.def');
		
		emutos_download('aes/mform.rsc', 'mform.rsc');
		emutos_download('aes/mform.def', 'mform.def');
		
		foreach ($linguas as $lang)
		{
			$lang = $lang['lang'];
			if ($lang != 'en')
			{
				emutos_download("po/$lang.po", "$lang.po");
			}
		}
	} else {
		read_linguas('LINGUAS', 1);
	}

	#
	# create images for desktop & aes
	#
	foreach ($linguas as $lang)
	{
		$lang = $lang['lang'];
		gen_images($lang, "../$lang", 1);
	}
	
	#
	# create images for icons
	#
	run(escapeshellarg("$top/rscview") . " --quote-html --create-html pngout.php --html-dir . --imagemap icon.rsc");
	$dir = '../icons';
	$stat = stat($dir);
	if (!$stat)
	{
		mkdir($dir);
	}
	check_generated();
	run("rm -f $dir/*.png");
	run("mv *.png pngout.php $dir");

	#
	# create images for cursors
	#
	run(escapeshellarg("$top/rscview") . " --quote-html --create-html pngout.php --html-dir . --imagemap mform.rsc");
	$dir = '../cursors';
	$stat = stat($dir);
	if (!$stat)
	{
		mkdir($dir);
	}
	check_generated();
	run("rm -f $dir/*.png");
	run("mv *.png pngout.php $dir");

	ob_end_flush();
	fclose($log);
	
	echo "</pre>\n";
}
	
echo "</body>\n";
echo "</html>\n";

?>
