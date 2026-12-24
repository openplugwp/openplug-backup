<?php
/**
 * Tables with every kind of data that is easy to lose. Returns the statements that make them; %p is the prefix.
 *
 * @package OpenPlug\Backup
 */

// phpcs:disable

$m = array( mb_chr(233), mb_chr(8364), 'a', 'B', "'", '\\', ' ' );
$all = ''; for ( $i = 1; $i < 256; $i++ ) $all .= chr( $i );
$q = array();
$q[] = "CREATE TABLE %popbt_big (id BIGINT UNSIGNED PRIMARY KEY, n INT)";
$q[] = "INSERT INTO %popbt_big VALUES ".implode(',',array_map(function($i){return "(1844674407370950".(1000+$i).",$i)";},range(1,1300)));
$q[] = "CREATE TABLE %popbt_sbig (a BIGINT, b BIGINT, PRIMARY KEY (a,b))";
$q[] = "INSERT INTO %popbt_sbig VALUES ".implode(',',array_map(function($i){return '(-9007199254740993,'.(9007199254740000+$i).')';},range(1,1300)));
$q[] = "CREATE TABLE %popbt_txt (k VARCHAR(60) COLLATE utf8mb4_unicode_ci PRIMARY KEY) DEFAULT CHARSET=utf8mb4";
$q[] = "INSERT IGNORE INTO %popbt_txt VALUES ".implode(',',array_map(function($i)use($m){return "('".addslashes($m[$i%6].$m[intdiv($i,6)%6].$i.$m[$i%5])."')";},range(1,1500)));
$q[] = "CREATE TABLE %popbt_lat (k CHAR(20) PRIMARY KEY, t TEXT) DEFAULT CHARSET=latin1";
$q[] = "INSERT IGNORE INTO %popbt_lat VALUES ".implode(',',array_map(function($i)use($m){return "('".addslashes($m[$i%6].$i)."', 0x".bin2hex(implode('',array_map('chr',range(1,255)))).")";},range(1,1300)));
$q[] = "CREATE TABLE %popbt_bin (k VARBINARY(20) PRIMARY KEY, b BINARY(4), u CHAR(9) CHARACTER SET ucs2, x VARCHAR(9) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin)";
$q[] = "INSERT INTO %popbt_bin VALUES ".implode(',',array_map(function($i){return "(0x".bin2hex(pack('n',$i)."\0'").",0x00ff,'é$i','🙂')";},range(1,1300)));
$q[] = "CREATE TABLE %popbt_mix (id INT PRIMARY KEY, d DOUBLE, f FLOAT, y YEAR, dt DATETIME(6) NOT NULL DEFAULT '0000-00-00 00:00:00', da DATE, ti TIME, ts TIMESTAMP(3) NULL, e ENUM('a','b'), s SET('x','y'), b BIT(64), j JSON, g GEOMETRY, dec1 DECIMAL(65,30), c VARCHAR(20) COMMENT 'a, CONSTRAINT `z` CHECK (; \n x' DEFAULT 'q;\\nw')";
$q[] = "INSERT INTO %popbt_mix VALUES (1,1.7976931348623157e308,3.4028234e38,2155,'0000-00-00 00:00:00','2026-00-00','-838:59:59','2026-03-29 00:30:00.123','','x,y',0xFFFFFFFFFFFFFFFF,'{\"a\":\"é🙂\\\\n\"}',ST_GeomFromText('POINT(1.1 2.2)'),12345678901234567890123456789012345.123456789012345678901234567890,NULL),(2,0.1,0.1,0,'9999-12-31 23:59:59.999999','0000-00-00','00:00:00',NULL,'b','',0,NULL,NULL,-0.000000000000000000000000000001,''),(0,-5e-324,1.17549435e-38,NULL,'2026-01-01','2026-01-01',NULL,NULL,NULL,NULL,1,'[]',NULL,0,'0')";
$q[] = "CREATE TABLE %popbt_part (id INT NOT NULL, y INT NOT NULL, PRIMARY KEY (id,y)) PARTITION BY RANGE (y) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN MAXVALUE)";
$q[] = "INSERT INTO %popbt_part VALUES (1,5),(2,50)";
$q[] = "CREATE TABLE %popbt_time (k DATETIME(6), t TIMESTAMP, n INT, PRIMARY KEY (k,t))";
$q[] = "INSERT INTO %popbt_time SELECT '2026-10-25 01:59:59.5', FROM_UNIXTIME(1792886400 + n*7), n FROM %popbt_big";
$q[] = "CREATE TABLE %popbt_name (`i``d` INT, `k``` ENUM('b','a'), `a b` INT, `e'f` TEXT, `g,h` FLOAT, `openplug 0` INT, `select` INT, `x``, ``y` INT, PRIMARY KEY (`i``d`,`k```))";
$q[] = "INSERT INTO %popbt_name VALUES ".implode(',',array_map(function($i){return "($i,'".($i%2?'a':'b')."',$i,'t',0.1,7,8,9)";},range(1,1300)));
$q[] = "CREATE TABLE %popbt_wide (id INT PRIMARY KEY,".implode(',',array_map(function($i){return "`a_column_with_a_name_as_long_as_the_database_accepts_it_$i` INT";},range(1,900))).")";
$q[] = "INSERT INTO %popbt_wide (id) VALUES (1),(2)";
return $q;
