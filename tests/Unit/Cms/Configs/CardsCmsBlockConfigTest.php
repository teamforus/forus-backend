<?php

namespace Tests\Unit\Cms\Configs;

use App\Services\CmsService\ImplementationBlocks\Configs\CardsCmsBlockConfig;
use App\Services\CmsService\ImplementationBlocks\Configs\CmsBlockConfig;
use Exception;
use Tests\Unit\Cms\CmsBlockTestCase;

class CardsCmsBlockConfigTest extends CmsBlockTestCase
{
    /**
     * @return void
     */
    public function testCardsConfigFieldsMatchExpectedSchema(): void
    {
        $config = new CardsCmsBlockConfig();

        $this->assertSame('Kaarten', $config->name());

        $this->assertSame([
            'section_title',
            'section_description',
            'content_alignment',
            'section_background_color',
            'section_spacing',
            'columns',
        ], array_column($config->fields(), 'key'));

        $this->assertSectionFields($config);

        $contentAlignment = $config->field('content_alignment');
        $columns = $config->field('columns');

        $this->assertSame(CmsBlockConfig::TYPE_TEXT, $contentAlignment['type']);
        $this->assertSame(CmsBlockConfig::CONTROL_SELECT, $contentAlignment['control']);
        $this->assertFalse($contentAlignment['required']);
        $this->assertSame(CardsCmsBlockConfig::CONTENT_ALIGNMENT_CENTER, $contentAlignment['default']);

        $this->assertSame([
            CardsCmsBlockConfig::CONTENT_ALIGNMENT_LEFT,
            CardsCmsBlockConfig::CONTENT_ALIGNMENT_CENTER,
            CardsCmsBlockConfig::CONTENT_ALIGNMENT_RIGHT,
        ], array_column($contentAlignment['options'], 'value'));

        $this->assertFalse($contentAlignment['translatable']);

        $this->assertSame(CmsBlockConfig::TYPE_NUMBER, $columns['type']);
        $this->assertSame(CmsBlockConfig::CONTROL_SELECT, $columns['control']);
        $this->assertTrue($columns['required']);
        $this->assertSame(CardsCmsBlockConfig::COLUMNS_THREE, $columns['default']);

        $this->assertSame([
            CardsCmsBlockConfig::COLUMNS_ONE,
            CardsCmsBlockConfig::COLUMNS_TWO,
            CardsCmsBlockConfig::COLUMNS_THREE,
            CardsCmsBlockConfig::COLUMNS_FOUR,
        ], array_column($columns['options'], 'value'));

        $this->assertFalse($columns['translatable']);
    }

    /**
     * @return void
     */
    public function testCardsConfigItemFieldsMatchExpectedSchema(): void
    {
        $config = new CardsCmsBlockConfig();

        $this->assertSame([CardsCmsBlockConfig::ITEM_TYPE_CARD], array_column($config->itemTypes(), 'key'));
        $this->assertSame('Kaart', $config->itemType(CardsCmsBlockConfig::ITEM_TYPE_CARD)['name']);
        $this->assertSame([], $config->itemFields('unknown'));

        $this->assertSame([
            'image',
            'title',
            'url',
            'target_blank',
        ], array_column($config->itemFields(CardsCmsBlockConfig::ITEM_TYPE_CARD), 'key'));

        $image = $config->itemField(CardsCmsBlockConfig::ITEM_TYPE_CARD, 'image');
        $title = $config->itemField(CardsCmsBlockConfig::ITEM_TYPE_CARD, 'title');
        $url = $config->itemField(CardsCmsBlockConfig::ITEM_TYPE_CARD, 'url');
        $targetBlank = $config->itemField(CardsCmsBlockConfig::ITEM_TYPE_CARD, 'target_blank');

        $this->assertSame(CmsBlockConfig::TYPE_MEDIA, $image['type']);
        $this->assertSame('implementation_block_media', $image['media_type']);
        $this->assertFalse($image['required']);
        $this->assertFalse($image['translatable']);

        $this->assertSame(CmsBlockConfig::TYPE_TEXT, $title['type']);
        $this->assertTrue($title['required']);
        $this->assertSame(100, $title['max']);
        $this->assertTrue($title['translatable']);

        $this->assertSame(CmsBlockConfig::TYPE_URL, $url['type']);
        $this->assertTrue($url['required']);
        $this->assertSame(200, $url['max']);
        $this->assertFalse($url['translatable']);

        $this->assertSame(CmsBlockConfig::TYPE_BOOLEAN, $targetBlank['type']);
        $this->assertSame(CmsBlockConfig::CONTROL_SELECT, $targetBlank['control']);
        $this->assertSame([false, true], array_column($targetBlank['options'], 'value'));
        $this->assertFalse($targetBlank['required']);
        $this->assertFalse($targetBlank['default']);
        $this->assertFalse($targetBlank['translatable']);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testAcceptsValidCardsBlockWithCardItems(): void
    {
        $page = $this->makeCmsPageAsOwner();
        $identity = $page->implementation->organization->identity;
        $media = $this->makeMedia('implementation_block_media', $identity);
        $blocks = $this->makeValidCmsCardsBlocksPayload($media->uid);

        $this->assertBlocksValid($page, null, $blocks);
    }

    /**
     * @return void
     */
    public function testRequiresCardTitleAndValidUrl(): void
    {
        $page = $this->makeCmsPageAsOwner();
        $blocks = $this->makeValidCmsCardsBlocksPayload();

        $blocks[0]['items'][0]['values']['title'] = null;
        $blocks[0]['items'][0]['values']['url'] = null;
        $blocks[0]['items'][1]['values']['url'] = 'not-a-url';

        $this->assertValidationErrors(function () use ($page, $blocks) {
            $this->validateBlocks($page, null, $blocks);
        }, [
            'cms_blocks.0.items.0.values.title',
            'cms_blocks.0.items.0.values.url',
            'cms_blocks.0.items.1.values.url',
        ]);
    }

    /**
     * @return void
     */
    public function testRejectsUnknownAlignmentColumnsAndTargetValues(): void
    {
        $page = $this->makeCmsPageAsOwner();
        $blocks = $this->makeValidCmsCardsBlocksPayload();

        $blocks[0]['values']['content_alignment'] = 'justify';
        $blocks[0]['values']['columns'] = 5;
        $blocks[0]['items'][0]['values']['target_blank'] = 'invalid';

        $this->assertValidationErrors(function () use ($page, $blocks) {
            $this->validateBlocks($page, null, $blocks);
        }, [
            'cms_blocks.0.values.content_alignment',
            'cms_blocks.0.values.columns',
            'cms_blocks.0.items.0.values.target_blank',
        ]);
    }

    /**
     * @return void
     */
    public function testAcceptsCardsBlockWithoutOptionalValues(): void
    {
        $page = $this->makeCmsPageAsOwner();
        $blocks = $this->makeValidCmsCardsBlocksPayload();

        $blocks[0]['values'] = ['columns' => CardsCmsBlockConfig::COLUMNS_ONE];

        $blocks[0]['items'][0]['values'] = [
            'title' => 'Gemeente Nijmegen',
            'url' => 'https://example.com/nijmegen',
        ];

        $this->assertBlocksValid($page, null, $blocks);
    }
}
