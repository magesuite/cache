<?php

declare(strict_types=1);

namespace MageSuite\Cache\Controller\Adminhtml\Cache;

class Listing extends \Magento\Backend\App\Action implements \Magento\Framework\App\Action\HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Backend::cache';

    public function execute(): \Magento\Framework\Controller\ResultInterface
    {
        $resultPage = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_PAGE);
        $resultPage->getConfig()->getTitle()->set(__('Cache clear log'));

        return $resultPage;
    }
}
