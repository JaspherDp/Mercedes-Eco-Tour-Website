<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../php/admin_reviews_helper.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach(['feedback'=>'feedback_id','hotel_resort_reviews'=>'review_id'] as $table=>$key){
    $pdo->exec("CREATE TABLE $table ($key INTEGER PRIMARY KEY,moderation_status TEXT,admin_note TEXT,admin_reply TEXT,moderated_by INT,moderated_at DATETIME,owner_reply TEXT,internal_note TEXT,responded_by INT)");
    $pdo->exec("INSERT INTO $table VALUES (1,'published',NULL,NULL,NULL,NULL,'Property response','Private owner note',99),(2,'published',NULL,NULL,NULL,NULL,NULL,NULL,NULL)");
}
$checks=0;
function reviewCheck(bool $ok,string $message): void { global $checks; if(!$ok)throw new RuntimeException($message);$checks++; }
function reviewThrows(callable $call,string $message): void {try{$call();}catch(Throwable $e){reviewCheck(true,$message);return;}reviewCheck(false,$message);}
$row=static fn(string $table,int $id=1)=>$pdo->query("SELECT * FROM $table WHERE ".($table==='feedback'?'feedback_id':'review_id')."=$id")->fetch(PDO::FETCH_ASSOC);
adminReviewSave($pdo,'hotel',1,'hidden','Admin only','Tourism reply',7);
reviewCheck($row('feedback')['moderation_status']==='published','Hotel ID must not target matching tourism feedback.');
$hotel=$row('hotel_resort_reviews');
reviewCheck($hotel['moderation_status']==='hidden'&&$hotel['admin_reply']==='Tourism reply'&&$hotel['admin_note']==='Admin only','Hotel administrator fields saved.');
reviewCheck($hotel['owner_reply']==='Property response'&&$hotel['internal_note']==='Private owner note'&&(int)$hotel['responded_by']===99,'Owner response, note and author preserved.');
reviewCheck((int)$hotel['moderated_by']===7&&$hotel['moderated_at']!==null,'Administrator audit saved.');
adminReviewSave($pdo,'feedback',1,'flagged','Tour note','Tour reply',8);
reviewCheck($row('hotel_resort_reviews')['moderation_status']==='hidden'&&$row('feedback')['moderation_status']==='flagged','Tourism update does not target matching hotel ID.');
$count=adminReviewBulkModerate($pdo,['hotel:1','feedback:1','hotel:1'],'published',9);
reviewCheck($count===2&&$row('hotel_resort_reviews')['moderation_status']==='published'&&$row('feedback')['moderation_status']==='published','Mixed-source bulk handles same IDs and duplicates.');
reviewCheck($row('hotel_resort_reviews')['admin_reply']==='Tourism reply','Bulk status preserves response.');
reviewThrows(fn()=>adminReviewSave($pdo,'hotel',999,'published','','',1),'Missing review rejected.');
reviewThrows(fn()=>adminReviewSave($pdo,'other',1,'published','','',1),'Invalid source rejected.');
reviewThrows(fn()=>adminReviewSave($pdo,'hotel',1,'deleted','','',1),'Invalid status rejected.');
reviewThrows(fn()=>adminReviewSave($pdo,'hotel',1,'published',str_repeat('a',3001),'',1),'Long note rejected.');
reviewThrows(fn()=>adminReviewSave($pdo,'hotel',1,'published','',str_repeat('a',2001),1),'Long reply rejected.');
foreach([[],['hotel:0'],['hotel:1 OR 1=1'],['hotel:1','malformed'],array_fill(0,101,'hotel:1')]as$values)reviewThrows(fn()=>adminReviewBulkModerate($pdo,$values,'hidden',1),'Invalid bulk selection rejected before writing.');
reviewCheck($row('hotel_resort_reviews')['moderation_status']==='published','Invalid selection leaves review unchanged.');
adminReviewBulkModerate($pdo,['2'],'flagged',1);
reviewCheck($row('feedback',2)['moderation_status']==='flagged'&&$row('hotel_resort_reviews',2)['moderation_status']==='published','Legacy numeric selections remain tourism-only.');
$pdo->exec("CREATE TRIGGER fail_hotel_update BEFORE UPDATE ON hotel_resort_reviews BEGIN SELECT RAISE(ABORT,'Fixture failure'); END");
reviewThrows(fn()=>adminReviewBulkModerate($pdo,['feedback:2','hotel:2'],'hidden',1),'Bulk failure rolls back both sources.');
reviewCheck($row('feedback',2)['moderation_status']==='flagged','Earlier source rolled back.');
echo "PASS: $checks administrator hotel review checks; SQLite fixtures only.\n";
