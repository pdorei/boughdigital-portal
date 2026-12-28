<?php

namespace Tests\Concerns;

use App\Models\PlatformIntegration;
use App\Services\Upwork\Client\UpworkActivityClient;
use App\Services\Upwork\UpworkConnects;
use App\Services\Upwork\UpworkProposalSubmitter;
use App\Services\Upwork\UpworkSchemaCheck;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Upwork's introspection as the live API answers it: a request that repeats
 * fields or inputFields is refused with Upwork's own words, and a type has
 * "fields" or "inputFields", never both. No call leaves the machine.
 */
trait FakesUpworkSchema
{
    /** The kinds in Upwork's docs ("definition-input-object"), written out so a wrong list in the code is found. */
    private array $upworkInputs = [
        'MarketplaceJobPostingsSearchFilter', 'Pagination', 'SearchTerm', 'CreateJobProposalInput', 'CreateProposalSelectedContractor',
        'CreateProposalQuestion', 'RoomFilter', 'RoomStoryFilter', 'StoryFilter', 'VendorProposalFilter', 'VendorProposalSortAttribute',
    ];

    /** @var list<string> the types asked for, in order */
    protected array $askedTypes = [];

    /** @var array<string, \Closure> type => its answer instead of the normal one */
    protected array $typeAnswers = [];

    /** @var list<string> "Type.field" that Upwork no longer has */
    protected array $droppedFields = [];

    protected function forgetSchemaCheck(): void
    {
        $integration = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $integration->forceFill(['settings' => [...$integration->settings, 'schema_check' => null]])->save();
    }

    protected function fakeUpworkSchema(): void
    {
        Http::fake(['api.upwork.com/graphql' => fn (Request $request) => $this->schemaAnswer($request)]);
    }

    protected function schemaAnswer(Request $request): PromiseInterface
    {
        foreach (['inputFields', 'fields'] as $list) {
            if (preg_match_all('/\b'.$list.'\b/', $request['query']) > 1) {
                return $this->badFaith("__Type.$list");
            }
        }
        if (preg_match_all('/\b__type\b/', $request['query']) !== 1) {
            return $this->badFaith('Query.__type');
        }

        $type = $request['variables']['name'];
        $this->askedTypes[] = $type;
        if (isset($this->typeAnswers[$type])) {
            return $this->typeAnswers[$type]();
        }

        return Http::response(['data' => ['__type' => $this->typeNode($type, $request['query'])]]);
    }

    /** @return array<string, mixed> */
    protected function typeNode(string $type, string $query = 'fields inputFields'): array
    {
        $names = collect([UpworkSchemaCheck::DISCOVERY, UpworkProposalSubmitter::SCHEMA, UpworkConnects::SCHEMA, ...array_values(UpworkActivityClient::SCHEMA)])
            ->flatMap(fn (array $group) => $group[$type] ?? [])->unique()
            ->reject(fn (string $field) => in_array("$type.$field", $this->droppedFields, true))
            ->push('somethingElse')->map(fn (string $name) => ['name' => $name])->values()->all();
        $input = in_array($type, $this->upworkInputs, true);
        $node = ['name' => $type];
        if (preg_match('/\bfields\b/', $query)) {
            $node['fields'] = $input ? null : $names;
        }
        if (preg_match('/\binputFields\b/', $query)) {
            $node['inputFields'] = $input ? $names : null;
        }

        return $node;
    }

    private function badFaith(string $field): PromiseInterface
    {
        return Http::response(['errors' => [['message' => "This request is not asking for introspection in good faith - $field is present too often!"]]]);
    }
}
