<?php

namespace App\Services\Upwork\Client;

/**
 * Reads what happened after a proposal was sent: message rooms, the outcome
 * of our own proposals and contract states. Queries only, no mutation, one
 * request per method. Each group is locked until UpworkCapabilities opens it.
 *
 * Docs (upwork-graphql-docs.html):
 * - roomList :15499, Room :56226, RoomFilter :79016, RoomConnection :56505.
 *   Permission "Messaging - Read-Only Access". objectReferenceId_eq is never
 *   sent, because Upwork can create a room for it.
 * - roomStories :15784, RoomStory :56601, RoomStoryFilter :79444, same permission.
 * - vendorProposals :9501, VendorProposal :43508, VendorProposalFilter :83756
 *   (status_eq is required, so one request per status), VendorProposalStatusName
 *   :84008. Permission "Client Proposals - Read And Write Access"; only read here.
 * - contractList :6106 (at most 10 ids), ContractDetails :35245, ContractStatus
 *   :64181. Permission "Offer - Read-Only Access".
 */
class UpworkActivityClient
{
    public const PAGE = 50;

    public const CONTRACT_IDS = 10;

    /** Fields the live schema must have, by capability. */
    public const SCHEMA = [
        'messages' => [
            'Query' => ['roomList', 'roomStories', 'user'],
            'RoomFilter' => ['subscribed_eq'],
            'Pagination' => ['first'],
            'RoomConnection' => ['edges'],
            'RoomEdge' => ['node'],
            'Room' => ['id', 'contractId', 'vendorProposal', 'latestStory'],
            'RoomStoryFilter' => ['roomId_eq', 'storyFilter'],
            'StoryFilter' => ['pagination'],
            'RoomStoryConnection' => ['edges'],
            'RoomStoryEdge' => ['node'],
            'RoomStory' => ['id', 'createdDateTime', 'user', 'message'],
            'VendorProposal' => ['id', 'marketplaceJobPosting'],
            'CurrentUser' => ['id'],
        ],
        'outcomes' => [
            'Query' => ['vendorProposals'],
            'VendorProposalFilter' => ['status_eq'],
            'VendorProposalSortAttribute' => ['field', 'sortOrder'],
            'VendorProposalsConnection' => ['edges'],
            'VendorProposalsEdge' => ['node'],
            'VendorProposal' => ['id', 'marketplaceJobPosting'],
        ],
        'contracts' => [
            'Query' => ['contractList'],
            'ContractList' => ['contracts'],
            'ContractDetails' => ['id', 'status'],
        ],
    ];

    private const ROOMS = <<<'GRAPHQL'
query rooms($filter: RoomFilter, $pagination: Pagination) {
  user { id }
  roomList(filter: $filter, pagination: $pagination, sortOrder: DESC) {
    edges { node { id contractId vendorProposal { id marketplaceJobPosting { id } } latestStory { createdDateTime user { id } } } }
  }
}
GRAPHQL;

    private const STORIES = <<<'GRAPHQL'
query stories($filter: RoomStoryFilter) {
  user { id }
  roomStories(filter: $filter) { edges { node { id createdDateTime user { id } message } } }
}
GRAPHQL;

    private const OUTCOMES = <<<'GRAPHQL'
query outcomes($filter: VendorProposalFilter!, $sortAttribute: VendorProposalSortAttribute!, $pagination: Pagination!) {
  vendorProposals(filter: $filter, sortAttribute: $sortAttribute, pagination: $pagination) {
    edges { node { id marketplaceJobPosting { id } } }
  }
}
GRAPHQL;

    private const CONTRACTS = 'query contracts($ids: [ID!]) { contractList(ids: $ids) { contracts { id status } } }';

    public function __construct(private GraphqlUpworkClient $client) {}

    /** @return array{user_id: ?string, rooms: list<array<string, mixed>>} */
    public function rooms(int $first = self::PAGE): array
    {
        $data = $this->read(self::ROOMS, ['filter' => ['subscribed_eq' => true], 'pagination' => ['first' => $first]], 'rooms');

        return ['user_id' => data_get($data, 'user.id'), 'rooms' => $this->nodes($data, 'roomList')];
    }

    /** @return array{user_id: ?string, stories: list<array<string, mixed>>} */
    public function stories(string $roomId): array
    {
        $data = $this->read(self::STORIES, ['filter' => ['roomId_eq' => $roomId, 'storyFilter' => ['pagination' => ['first' => 30]]]], 'stories');

        return ['user_id' => data_get($data, 'user.id'), 'stories' => $this->nodes($data, 'roomStories')];
    }

    /** @return list<array<string, mixed>> */
    public function outcomes(string $status, int $first = self::PAGE): array
    {
        return $this->nodes($this->read(self::OUTCOMES, [
            'filter' => ['status_eq' => $status],
            'sortAttribute' => ['field' => 'MODIFIEDDATETIME', 'sortOrder' => 'DESC'],
            'pagination' => ['first' => $first],
        ], 'outcomes'), 'vendorProposals');
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function contracts(array $ids): array
    {
        $data = $this->read(self::CONTRACTS, ['ids' => array_slice($ids, 0, self::CONTRACT_IDS)], 'contracts');

        return array_values(array_filter((array) data_get($data, 'contractList.contracts'), 'is_array'));
    }

    /** Only a complete answer counts. A refusal closes this read and leaves the connection alone. */
    private function read(string $query, array $variables, string $kind): array
    {
        try {
            $data = $this->client->post($query, $variables, $kind);
        } catch (UpworkForbiddenException) {
            throw new UpworkScopeException('Upwork refused this read. Check the permission of the API key, connect again and press Check access.');
        }
        foreach ($this->client->pullWarnings() as $warning) {
            if ($warning['type'] === 'missing_scope') {
                throw new UpworkScopeException($warning['message'], $warning['fields']);
            }

            throw new UpworkApiException($warning['message']);
        }

        return $data;
    }

    private function nodes(array $data, string $query): array
    {
        return collect((array) data_get($data, "$query.edges"))->pluck('node')->filter(fn ($node) => is_array($node))->values()->all();
    }
}
