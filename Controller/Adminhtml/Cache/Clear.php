<?php

declare(strict_types=1);

namespace MageSuite\Cache\Controller\Adminhtml\Cache;

class Clear extends \Magento\Backend\App\Action implements \Magento\Framework\App\Action\HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Backend::cache';

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        protected \MageSuite\Cache\Service\CacheCleaner $cacheCleaner,
        protected \MageSuite\Cache\Helper\Url $url
    ) {
        parent::__construct($context);
    }

    public function execute(): \Magento\Framework\App\ResponseInterface
    {
        $params = $this->getRequest()->getParams();
        $tags = $this->getCacheTags($params);

        try {
            $this->cacheCleaner->cleanByTags($tags);

            $this->messageManager->addSuccessMessage(__('Cache for specified tag/URL was successfully flushed'));
        } catch (\Exception $exception) {
            $this->messageManager->addErrorMessage(__('There was an error when clearing cache: %1', $exception->getMessage()));
        }

        return $this->_redirect($this->_redirect->getRefererUrl());
    }

    protected function getCacheTags(array $params): array
    {
        $tags = [];

        if (isset($params['tag'])) {
            $tags += explode(',', $params['tag']);
        }

        if (!empty($params['url'])) {
            $tags[] = md5($this->url->normalize($params['url'])); //phpcs:ignore
        }

        return $tags;
    }
}
