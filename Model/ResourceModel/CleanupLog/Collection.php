<?php

declare(strict_types=1);

namespace MageSuite\Cache\Model\ResourceModel\CleanupLog;

class Collection extends \Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection
{
    public function __construct(
        \Magento\Framework\Data\Collection\EntityFactoryInterface $entityFactory,
        \Psr\Log\LoggerInterface $logger,
        \Magento\Framework\Data\Collection\Db\FetchStrategyInterface $fetchStrategy,
        \Magento\Framework\Event\ManagerInterface $eventManager,
        protected \Magento\Framework\Stdlib\DateTime\TimezoneInterface $timezone,
        protected \Magento\Framework\Escaper $escaper,
        ?\Magento\Framework\DB\Adapter\AdapterInterface $connection = null,
        ?\Magento\Framework\Model\ResourceModel\Db\AbstractDb $resource = null
    ) {
        parent::__construct($entityFactory, $logger, $fetchStrategy, $eventManager, $connection, $resource);
    }

    protected function _construct(): void
    {
        $this->_init(\MageSuite\Cache\Model\CleanupLog::class, \MageSuite\Cache\Model\ResourceModel\CleanupLog::class);
        $this->_setIdFieldName('id');
    }

    public function _beforeLoad(): self
    {
        $this->join(
            ['stacktrace' => $this->getTable('cache_cleanup_log_stacktrace')],
            'main_table.stacktrace_id=stacktrace.id',
            ['stacktrace', 'hash']
        );

        return parent::_beforeLoad();
    }

    public function _afterLoad(): self
    {
        foreach ($this->getItems() as $item) {
            $this->buildItem($item);
        }

        return parent::_afterLoad();
    }

    public function addFieldToFilter(mixed $field, mixed $condition = null): self
    {
        if ($field == 'fulltext') {
            return parent::addFieldToFilter('context', ['like' => sprintf('%%%s%%', $condition['fulltext'])]);
        }

        return parent::addFieldToFilter($field, $condition);
    }

    protected function getExtra(array $context): string
    {
        $lines = [];

        if (isset($context['url'])) {
            $lines[] = sprintf('URL: %s', $context['url']);
        }

        if (!empty($context['cli'])) {
            $lines[] = sprintf('CLI: %s', $context['command'] ?? '');
        }

        if (!empty($context['admin_user'])) {
            $lines[] = sprintf('Admin user: %s', $context['admin_user']);
        }

        if (isset($context['object_class'])) {
            $lines[] = sprintf('Object class: %s', $context['object_class']);
        }

        if (isset($context['tag_resolving_strategy'])) {
            $lines[] = sprintf('Resolving strategy: %s', $context['tag_resolving_strategy']);
        }

        return implode('', array_map(fn (string $line): string => sprintf('%s<br>', $this->escaper->escapeHtml($line)), $lines));
    }

    protected function getStackTrace(string $id, string $stackTrace, string $hash): string
    {
        $htmlElementId = $this->escaper->escapeHtmlAttr(sprintf('%s_%s', $hash, $id));
        $stackTrace = nl2br($this->escaper->escapeHtml($stackTrace));

        return <<<HTML
                <a onclick="javascript: openStacktrace('$htmlElementId')">Show stacktrace</a>
                <div id="stacktrace-modal-{$htmlElementId}" style="display:none;">
                    {$stackTrace}
                </div>

HTML;
    }

    protected function getType(array $context): string
    {
        if (!empty($context['tag_registered_for_cleanup'])) {
            return '<span class="grid-severity-minor"><span>TAG REGISTRATION</span></span>';
        }

        if (!empty($context['varnish'])) {
            return '<span class="grid-severity-external"><span>VARNISH</span></span>';
        }

        return '<span class="grid-severity-critical"><span>REDIS</span></span>';
    }

    public function getEntities(array $context): string
    {
        if (isset($context['tags'])) {
            return sprintf('Tags: %s', implode(' ', $context['tags']));
        }

        if (isset($context['cache_type'])) {
            return sprintf('Cache type: %s', $context['cache_type']);
        }

        if (isset($context['flush_magento'])) {
            return 'Flush Magento';
        }

        if (isset($context['flush_storage'])) {
            return 'Flush Storage';
        }

        return '';
    }

    protected function buildItem(\Magento\Framework\DataObject $item): void
    {
        $context = json_decode((string)$item->getContext(), true) ?: [];

        $stackTrace = $this->getStackTrace((string)$item->getData('id'), (string)$item->getData('stacktrace'), (string)$item->getData('hash'));

        $item->setExecutedAt($this->timezone->date($item->getExecutedAt())->format('Y-m-d H:i:s'));
        $item->setType($this->getType($context));
        $item->setEntities($this->getEntities($context));
        $item->setExtra($this->getExtra($context));
        $item->setStackTrace($stackTrace);
    }
}
