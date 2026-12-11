<?php
declare(strict_types=1);

function testProjectRevisionPrecisionMigration(ApiSecurityFixture $fixture): void
{
    $fixture->db->query('ALTER TABLE FbProject MODIFY COLUMN UpdatedAt DATETIME NOT NULL');
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName='008_project_revision_precision.php'");
    $before = $fixture->db->query('SELECT ProjectID,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC);
    fb_runPendingMigrations($fixture->db);
    fb_runPendingMigrations($fixture->db);
    $after = $fixture->db->query('SELECT ProjectID,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC);
    foreach ($before as $i => $row) {
        TestRunner::assertTrue($row['Content'] === $after[$i]['Content']
            && $row['UpdatedAt'] . '.000000' === $after[$i]['UpdatedAt'], 'Date precision migration preserves content and timestamps');
    }
}

function testProjectWorkingRevisionMigration(ApiSecurityFixture $fixture): void
{
    $fixture->db->query('ALTER TABLE FbProject DROP COLUMN Revision');
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName='009_project_working_revision.php'");
    $before=$fixture->db->query('SELECT ProjectID,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC);
    fb_runPendingMigrations($fixture->db);
    $fixture->db->query('UPDATE FbProject SET Revision=9 WHERE ProjectID=1');
    fb_runPendingMigrations($fixture->db);
    TestRunner::assertTrue($before===$fixture->db->query('SELECT ProjectID,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC),
        'Adding Revision preserves existing working content and UpdatedAt');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbProject WHERE Revision=1')===count($before)-1
        &&$fixture->scalar('SELECT Revision FROM FbProject WHERE ProjectID=1')===9,
        'Existing workings start at 1 and migration retries never reset advanced revisions');
}

function testProjectRevisionResponses(ApiSecurityFixture $fixture): void
{
    $created=$fixture->request('api/project.php','POST',$fixture->ownerToken,
        ['Name'=>'revision fixture','Description'=>'synthetic','Visibility'=>0]);
    TestRunner::assertTrue($created['status']===200&&$created['body']['Revision']===1&&isset($created['body']['UpdatedAt']),
        'Create returns committed Revision 1 and UpdatedAt');
    $guid=$created['body']['projectGuid'];
    $revision=1;
    for($i=0;$i<3;$i++){
        $updated=$fixture->request('api/project.php','PUT',$fixture->ownerToken,
            ['ProjectGuid'=>$guid,'ExpectedRevision'=>$revision,'Description'=>'revision '.$i]);
        TestRunner::assertTrue($updated['status']===200&&$updated['body']['Revision']===$revision+1,
            'Each rapid conditional update increments Revision exactly once');
        $revision=$updated['body']['Revision'];
        $metadata=$fixture->request('api/project.php?guid='.$guid,'GET',$fixture->ownerToken);
        TestRunner::assertTrue($metadata['body']['Revision']===$revision&&$metadata['body']['UpdatedAt']===$updated['body']['UpdatedAt'],
            'Update response and stored metadata agree on committed Revision and date');
    }
    $legacy=$fixture->request('api/project.php','PUT',$fixture->ownerToken,['ProjectGuid'=>$guid,'Description'=>'legacy']);
    TestRunner::assertTrue($legacy['status']===200&&$legacy['body']['Revision']===$revision+1,
        'Legacy unconditioned updates also advance Revision');
    $revision=$legacy['body']['Revision'];
    $fixture->db->query("UPDATE FbProject SET UpdatedAt='2099-01-01 00:00:00.000000' WHERE Guid='".$guid."'");
    $clock=$fixture->request('api/project.php','PUT',$fixture->ownerToken,
        ['ProjectGuid'=>$guid,'ExpectedRevision'=>$revision,'Description'=>'date is not the revision']);
    TestRunner::assertTrue($clock['status']===200&&$clock['body']['Revision']===$revision+1
        &&strcmp($clock['body']['UpdatedAt'],'2099-01-01 00:00:00.000000')<0,
        'Revision is independent of the display date; no synthetic timestamp increment remains');
    $listed=$fixture->request('api/projects.php?mine=1','GET',$fixture->ownerToken)['body'];
    $match=array_values(array_filter($listed,static fn(array $p):bool=>$p['Guid']===$guid));
    TestRunner::assertTrue(count($match)===1&&$match[0]['Revision']===$clock['body']['Revision'],
        'Discovery returns the same working Revision');
}

function testProjectRevisionConflicts(ApiSecurityFixture $fixture): void
{
    $initial = $fixture->request('api/project.php?guid='.$fixture->privateGuid,'GET',$fixture->ownerToken)['body']['Revision'];
    $first = $fixture->request('api/project.php','PUT',$fixture->ownerToken,
        ['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$initial,'Name'=>'winner']);
    TestRunner::assertTrue($first['status']===200,'First client updates its observed revision');
    $before = $fixture->db->query('SELECT * FROM FbProject WHERE ProjectID=1')->fetch_assoc();
    $usage = $fixture->db->query('SELECT * FROM FbProjectUsage ORDER BY SourceProjectID,TargetProjectGuid')->fetch_all(MYSQLI_ASSOC);
    $loser = $fixture->request('api/project.php','PUT',$fixture->ownerToken,
        ['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$initial,'Name'=>'loser','Classification'=>'Solution','ContentBase64'=>'invalid']);
    TestRunner::assertTrue($loser['status']===409 && $loser['body']['errorCode']==='PROJECT_REVISION_CONFLICT'
        && $loser['body']['Revision']===$first['body']['Revision'], 'Stale content/metadata update reports current revision before scanning');
    TestRunner::assertTrue($before===$fixture->db->query('SELECT * FROM FbProject WHERE ProjectID=1')->fetch_assoc()
        && $usage===$fixture->db->query('SELECT * FROM FbProjectUsage ORDER BY SourceProjectID,TargetProjectGuid')->fetch_all(MYSQLI_ASSOC),
        'Conflict leaves metadata, content, timestamp and dependency index unchanged');
    foreach ([null,'',[],true,0,-1,1.5,'1','2026-01-01 00:00:00'] as $invalid) {
        $response=$fixture->request('api/project.php','PUT',$fixture->ownerToken,
            ['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$invalid,'Name'=>'invalid']);
        TestRunner::assertTrue($response['status']===400,'Malformed conditional revisions are rejected');
    }
    $denied=$fixture->request('api/project.php','PUT',$fixture->otherToken,
        ['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$initial,'Name'=>'foreign']);
    TestRunner::assertTrue($denied['status']===403 && !isset($denied['body']['Revision']), 'Foreign callers cannot inspect current revision through conflicts');
    $failed=$fixture->request('api/project.php','PUT',$fixture->ownerToken,
        ['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$first['body']['Revision'],'Name'=>'partial','ContentBase64'=>'invalid']);
    TestRunner::assertTrue($failed['status']===400
        && $before===$fixture->db->query('SELECT * FROM FbProject WHERE ProjectID=1')->fetch_assoc(), 'Failed content validation rolls back preceding metadata writes');
}

function testProjectRevisionLockRecheck(ApiSecurityFixture $fixture): void
{
    $initial=$fixture->request('api/project.php?guid='.$fixture->privateGuid,'GET',$fixture->ownerToken)['body']['Revision'];
    $resultFile=$fixture->testRoot.'/revision-worker.json';
    $body=json_encode(['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$initial,'Name'=>'stale worker']);
    $url=$fixture->baseUrl.'/api/project.php';
    $code='$context=stream_context_create(["http"=>["method"=>"PUT","ignore_errors"=>true,"timeout"=>15,"header"=>'
        .var_export("Content-Type: application/json\r\nAuthorization: Bearer ".$fixture->ownerToken,true).',"content"=>'.var_export($body,true).']]);'
        .'$raw=file_get_contents('.var_export($url,true).',false,$context);'
        .'file_put_contents('.var_export($resultFile,true).',json_encode(["headers"=>$http_response_header,"body"=>json_decode($raw,true)]));';
    $fixture->db->begin_transaction();
    $fixture->db->query('SELECT ProjectID FROM FbProject WHERE ProjectID=1 FOR UPDATE');
    $worker=proc_open([PHP_BINARY,'-r',$code],[0=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','r'],
        1=>['file',$fixture->testRoot.'/worker.log','a'],2=>['file',$fixture->testRoot.'/worker.log','a']],$pipes);
    try {
        $waiting=false;
        for($i=0;$i<100;$i++) {
            $waiting=$fixture->scalar("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE ID<>CONNECTION_ID() AND INFO LIKE 'SELECT ProjectID, CreatedBy, UpdatedAt, Revision FROM FbProject%FOR UPDATE'")>0;
            if($waiting) break;
            usleep(20000);
        }
        TestRunner::assertTrue($waiting,'Conditional HTTP update waits on the project row lock');
        $fixture->db->query("UPDATE FbProject SET Description='concurrent winner',Revision=Revision+1 WHERE ProjectID=1");
        $fixture->db->commit();
        TestRunner::assertTrue(is_resource($worker)&&proc_close($worker)===0,'Blocked HTTP worker completes');
        $worker=null;
        $result=json_decode(file_get_contents($resultFile),true);
        TestRunner::assertTrue(str_contains($result['headers'][0],'409')&&$result['body']['errorCode']==='PROJECT_REVISION_CONFLICT',
            'Revision is rechecked after acquiring the lock, not only before the transaction');
        TestRunner::assertTrue($fixture->db->query('SELECT Name,Description FROM FbProject WHERE ProjectID=1')->fetch_assoc()
            ===['Name'=>'private','Description'=>'concurrent winner'],'Competing update cannot overwrite the winning transaction');
    } finally {
        $fixture->db->rollback();
        if(is_resource($worker)){proc_terminate($worker);proc_close($worker);}
    }
}

function testProjectContentRevisionCommit(ApiSecurityFixture $fixture): void
{
    // Only the private fixture copy replaces the external scan verdict. Shipped scan enforcement is unchanged.
    $scan=file_get_contents($fixture->root.'/api/helpers/virus_scan_helper.php');
    $scan=str_replace('__DIR__',var_export($fixture->root.'/api/helpers',true),$scan);
    $scan=str_replace("$"."scanResult = fb_scanBinaryWithVirusTotal($"."binaryContent, $"."filename);",
        "$"."scanResult = ['ok' => true];",$scan,$count);
    TestRunner::assertTrue($count===1,'The isolated fixture replaces exactly the external scanner boundary');
    file_put_contents($fixture->testRoot.'/scan-fixture.php',$scan);
    $endpoint=str_replace("require_once 'helpers/virus_scan_helper.php';",
        'require_once '.var_export($fixture->testRoot.'/scan-fixture.php',true).';',file_get_contents($fixture->root.'/api/project.php'),$count);
    TestRunner::assertTrue($count===1,'The private endpoint copy keeps real auth, validation and transaction handling');
    file_put_contents($fixture->testRoot.'/project-fixture.php',$endpoint);
    $router='<?php if(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/api/project.php"){chdir('
        .var_export($fixture->root.'/api',true).');require '.var_export($fixture->testRoot.'/project-fixture.php',true).';return true;}return false;';
    file_put_contents($fixture->testRoot.'/router.php',$router);
    $fixture->startTestServer(false,true,$fixture->testRoot.'/router.php');
    require_once __DIR__.'/../support/ArchiveFixture.php';
    $revision=$fixture->request('api/project.php?guid='.$fixture->privateGuid,'GET',$fixture->ownerToken)['body']['Revision'];
    $stable=$fixture->db->query('SELECT * FROM FbProjectVersion ORDER BY ProjectVersionID')->fetch_all(MYSQLI_ASSOC);
    foreach([false,true] as $combined){
        $content=ArchiveFixture::create(['project_file.json'=>json_encode(['FlowBlocks'=>[],'Notice'=>$combined?'combined':'content only'])]);
        $body=['ProjectGuid'=>$fixture->privateGuid,'ExpectedRevision'=>$revision,'ContentBase64'=>base64_encode($content)];
        if($combined){$body['Description']='combined publication';$body['Classification']='Solution';}
        $saved=$fixture->request('api/project.php','PUT',$fixture->ownerToken,$body);
        TestRunner::assertTrue($saved['status']===200&&$saved['body']['Revision']===$revision+1,
            'SaveContent and combined metadata/content requests each commit exactly one new revision');
        $revision=$saved['body']['Revision'];
        $download=$fixture->request('api/project_content.php?guid='.$fixture->privateGuid,'GET',$fixture->ownerToken);
        TestRunner::assertTrue($download['status']===200&&$download['body']['Content']===base64_encode($content)
            &&$download['body']['Revision']===$revision&&$download['body']['UpdatedAt']===$saved['body']['UpdatedAt'],
            'Working content is returned together with its own exact committed revision and date');
        TestRunner::assertTrue($fixture->scalar('SELECT Revision FROM FbProject WHERE ProjectID=1')===$revision,
            'Reading content and counting downloads does not advance the working revision');
    }
    TestRunner::assertTrue($stable===$fixture->db->query('SELECT * FROM FbProjectVersion ORDER BY ProjectVersionID')->fetch_all(MYSQLI_ASSOC),
        'Working revisions do not rewrite stable snapshots or their version numbers');
}
