<?php namespace Hampel\SparkPostMail\Traits;

trait ContextAwareTrait
{
    /**
     * Any context to be added to logs.
     *
     * @var array<string, mixed>
     */
    protected $context = [];

    /**
     * Add context to all future logs.
     *
     * @param  array<string, mixed>  $context
     * @return $this
     */
    public function setContext(array $context = [])
    {
        $this->context = array_merge($this->context, $context);

        return $this;
    }
}
