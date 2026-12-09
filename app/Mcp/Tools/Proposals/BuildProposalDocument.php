<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Support\Settings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Generates the PDF document of a commercial proposal in Dolibarr.
 *
 * PUT documents/builddoc writes the file into the documents of the
 * proposal, replacing the previous one, and answers with the whole file
 * encoded in base64. The answer keeps a reference to the file instead: its
 * name, size and the address that opens it in Dolibarr. A model reading a
 * PDF in base64 learns nothing from it, at the cost of tens of thousands of
 * tokens, while the person can open the link with their own Dolibarr
 * session.
 *
 * Dolibarr requires the right to create proposals to build one, and up to
 * 24.0.3 checks no third party restriction for internal users: the proposal is read
 * first, through the proposals API that does. The endpoint finds the
 * proposal from the file name, REF/REF.pdf.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('build_proposal_document')]
#[Description('Generate (or regenerate) the PDF of a commercial proposal in Dolibarr, where it is attached to the proposal and replaces the previous one. Returns the file name, its size and, when known, the address that opens it in Dolibarr; not the file content.')]
class BuildProposalDocument extends DolibarrTool
{
    use InteractsWithProposals;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['propal.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->min(1)->description('Exact numeric Dolibarr proposal ID.')->required(),
            'template' => $schema->string()->pattern('^[A-Za-z0-9_]{1,64}$')->description('Name of the PDF model, such as azur or cyan. Default: the model of the proposal, or the default model of Dolibarr.'),
            'langcode' => $schema->string()->pattern('^[a-z]{2,3}_[A-Z]{2}$')->description('Language of the document, such as fr_FR or en_US. Default: the language of Dolibarr.'),
        ];
    }

    /**
     * Read the proposal, build its document and describe the file.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $ref = (string) ($this->fetchProposal($context, $id)['ref'] ?? '');

        if ($ref === '') {
            return Response::error("Proposal {$id} has no reference to name its document after.");
        }

        $file = "{$ref}/{$ref}.pdf";
        $payload = ['modulepart' => 'propal', 'original_file' => $file];

        if ($request->filled('template')) {
            $payload['doctemplate'] = $request->string('template')->toString();
        }

        if ($request->filled('langcode')) {
            $payload['langcode'] = $request->string('langcode')->toString();
        }

        try {
            $built = $context->client->put('documents/builddoc', $payload);
        } catch (DolibarrApiException $e) {
            if ($e->status === 404 && str_contains($e->getMessage(), 'File not found')) {
                return Response::error("Dolibarr ran the document model but wrote no file {$ref}.pdf: the model produces another format than PDF.");
            }

            throw $e;
        }

        $built = is_array($built) ? $built : [];

        return $this->json(array_filter([
            'proposal_id' => $id,
            'ref' => $ref,
            'filename' => $built['filename'] ?? basename($file),
            'content_type' => $built['content-type'] ?? null,
            'size' => $built['filesize'] ?? null,
            'template' => ($built['template'] ?? '') === '' ? null : $built['template'],
            'langcode' => $built['langcode'] ?? null,
            'url' => $this->documentUrl($file),
        ], fn(mixed $value): bool => $value !== null));
    }

    /**
     * Address of the Dolibarr page that serves a proposal document to a
     * logged-in user, derived from the configured API URL, or null when
     * that URL is not the usual /api/index.php or /api.
     */
    private function documentUrl(string $file): ?string
    {
        $api = app(Settings::class)->dolibarrUrl();

        if ($api === null || preg_match('#^(https?://.+?)/api(?:/index\.php)?/?$#', $api, $matches) !== 1) {
            return null;
        }

        return $matches[1] . '/document.php?' . http_build_query(['modulepart' => 'propal', 'file' => $file]);
    }
}
