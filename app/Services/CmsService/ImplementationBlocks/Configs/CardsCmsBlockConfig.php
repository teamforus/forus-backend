<?php

namespace App\Services\CmsService\ImplementationBlocks\Configs;

class CardsCmsBlockConfig extends CmsBlockConfig
{
    public const string KEY = 'cards';
    public const string ITEM_TYPE_CARD = 'card';
    public const int COLUMNS_ONE = 1;
    public const int COLUMNS_TWO = 2;
    public const int COLUMNS_THREE = 3;
    public const int COLUMNS_FOUR = 4;

    /**
     * @return string
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @return string
     */
    public function name(): string
    {
        return $this->blockText('name');
    }

    /**
     * @return string[]
     */
    public function allowedPageTypes(): array
    {
        return $this->allowedPageTypesWithGenericCmsBlocks();
    }

    /**
     * @return array[]
     */
    public function fields(): array
    {
        return [
            $this->sectionTitleField(),
            $this->sectionDescriptionField(),
            $this->contentAlignmentField(self::CONTENT_ALIGNMENT_CENTER),
            $this->sectionBackgroundColorField(),
            $this->sectionSpacingField(),
            [
                'key' => 'columns',
                'name' => $this->fieldText('columns', 'name'),
                'type' => self::TYPE_NUMBER,
                'control' => self::CONTROL_SELECT,
                'options' => [[
                    'value' => self::COLUMNS_ONE,
                    'name' => $this->fieldOptionText('columns', 'columns_1'),
                ], [
                    'value' => self::COLUMNS_TWO,
                    'name' => $this->fieldOptionText('columns', 'columns_2'),
                ], [
                    'value' => self::COLUMNS_THREE,
                    'name' => $this->fieldOptionText('columns', 'columns_3'),
                ], [
                    'value' => self::COLUMNS_FOUR,
                    'name' => $this->fieldOptionText('columns', 'columns_4'),
                ]],
                'required' => true,
                'default' => self::COLUMNS_THREE,
                'translatable' => false,
            ]];
    }

    /**
     * @return array[]
     */
    public function itemTypes(): array
    {
        return [[
            'key' => self::ITEM_TYPE_CARD,
            'name' => $this->itemText(self::ITEM_TYPE_CARD, 'name'),
            'fields' => $this->itemFields(self::ITEM_TYPE_CARD),
        ]];
    }

    /**
     * @param string $itemTypeKey
     * @return array[]
     */
    public function itemFields(string $itemTypeKey): array
    {
        if ($itemTypeKey !== self::ITEM_TYPE_CARD) {
            return [];
        }

        return [[
            'key' => 'image',
            'name' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'image', 'name'),
            'type' => self::TYPE_MEDIA,
            'media_type' => 'implementation_block_media',
            'required' => false,
            'translatable' => false,
        ], [
            'key' => 'title',
            'name' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'title', 'name'),
            'type' => self::TYPE_TEXT,
            'placeholder' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'title', 'placeholder'),
            'required' => true,
            'max' => 100,
            'translatable' => true,
        ], [
            'key' => 'url',
            'name' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'url', 'name'),
            'type' => self::TYPE_URL,
            'placeholder' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'url', 'placeholder'),
            'required' => true,
            'max' => 200,
            'translatable' => false,
        ], [
            'key' => 'target_blank',
            'name' => $this->itemFieldText(self::ITEM_TYPE_CARD, 'target_blank', 'name'),
            'type' => self::TYPE_BOOLEAN,
            'control' => self::CONTROL_SELECT,
            'options' => [[
                'value' => false,
                'name' => $this->itemFieldOptionText(self::ITEM_TYPE_CARD, 'target_blank', 'same_tab'),
            ], [
                'value' => true,
                'name' => $this->itemFieldOptionText(self::ITEM_TYPE_CARD, 'target_blank', 'new_tab'),
            ]],
            'required' => false,
            'default' => false,
            'translatable' => false,
        ]];
    }
}
