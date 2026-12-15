<?php

namespace Tests\Feature;

use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Services\DatabaseRestorer;
use Tests\TestCase;

class RestoreFreezeTest extends TestCase
{
    protected function tearDown(): void
    {
        DatabaseRestorer::unfreeze();
        parent::tearDown();
    }

    public function test_a_central_restore_pauses_every_company_and_unfreeze_resumes_them(): void
    {
        $this->assertFalse((new CurrentCompany)->isDown(7));
        DatabaseRestorer::freeze('central');
        $c = new CurrentCompany;
        $this->assertTrue($c->isDown(7));
        $this->assertTrue($c->isDown(8));
        $this->assertTrue($c->systemDown());
        $this->assertStringContainsString('restored', (string) $c->downInfo(7)['message']);
        DatabaseRestorer::unfreeze();
        $this->assertFalse((new CurrentCompany)->isDown(7));
    }

    public function test_a_company_restore_pauses_only_that_company(): void
    {
        DatabaseRestorer::freeze('tenant-7-erply_c7');
        $c = new CurrentCompany;
        $this->assertTrue($c->isDown(7));
        $this->assertFalse($c->isDown(8));
        $this->assertFalse($c->systemDown());
    }

    public function test_running_syncs_are_found_by_their_fresh_lock_files(): void
    {
        $f = sys_get_temp_dir().'/erply_sync_zz_test_job.lock';
        file_put_contents($f, '1');
        try {
            $this->assertContains('zz_test_job', DatabaseRestorer::runningSyncs());
            touch($f, time() - 700); // stale: the sync commands ignore it too
            $this->assertNotContains('zz_test_job', DatabaseRestorer::runningSyncs());
        } finally {
            @unlink($f);
        }
    }
}
