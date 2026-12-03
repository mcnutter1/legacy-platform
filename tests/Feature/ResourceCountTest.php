<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tab badges: r/{type}/count equals the rows the list returns across pages, with the same filters and access. */
class ResourceCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_count_matches_the_filtered_visible_list(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint, $private] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One'])->json('data.id');
        $other = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Two'])->json('data.id');
        foreach (range(1, 3) as $i) {
            $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $person, 'kind' => 'airline', 'program' => "Example Air {$i}"])->assertCreated();
        }
        $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $private->id, 'person_id' => $person, 'kind' => 'hotel', 'program' => 'Example Hotels'])->assertCreated();
        $gone = $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $person, 'kind' => 'other', 'program' => 'Example Old'])->assertCreated()->json('data');
        $this->withHeaders(['If-Match' => (string) $gone['edit_version']])->send('DELETE', $this->wsUrl($ws, "r/person_programs/{$gone['id']}"))->assertOk();
        $this->send('POST', $this->wsUrl($ws, 'r/person_programs'), ['scope_id' => $joint->id, 'person_id' => $other, 'kind' => 'airline', 'program' => 'Example Air'])->assertCreated();

        $count = fn (string $q) => $this->getJson($this->wsUrl($ws, "r/person_programs/count?{$q}"))->assertOk()->json('data.count');
        $list = fn (string $q) => count($this->getJson($this->wsUrl($ws, "r/person_programs?limit=200&{$q}"))->json('data'));
        $this->assertSame(4, $count("filter[person_id]={$person}"), 'archived rows are not counted');
        $this->assertSame($list("filter[person_id]={$person}"), $count("filter[person_id]={$person}"));
        $this->assertSame(1, $count("filter[person_id]={$person}&filter[kind]=hotel"));
        $this->assertSame(5, $count(''));

        $member = $this->makeUser('member');
        $this->addMember($ws, $member);
        $this->signIn($member);
        $this->assertSame($list(''), $count(''), 'only what the viewer can see');
    }
}
