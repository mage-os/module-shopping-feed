<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Model\Product;

/** Shared markup removal for default cleaning and explicit Strip tags; entities are preserved. */
class Markup
{
    /**
     * Remove tags and executable blocks, leaving spaces at text boundaries.
     *
     * Possessive quantifiers keep long tags, such as inline images, within the PCRE limits.
     *
     * @param string $field
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException when a value still exceeds the PCRE limits
     */
    public function remove(string $field): string
    {
        // Discard unfinished tags before stripping later complete tags, preserving their text.
        $field = $this->replace(
            '~</?[a-z][a-z0-9:-]*(?=[\s/>]|$)[^<>]*+(?=</?[a-z][a-z0-9:-]*(?=[\s/>]|$)|$)~i',
            $field
        );
        $field = $this->replace('~<(script|style)\b[^>]*>.*?(?:</\1\s*>|$)~is', $field);
        $tags = <<<'REGEX'
~
    <!--.*?(?:-->|$)
    | <![a-z][^>]*>
    | </?[a-z][a-z0-9:-]*(?=[\s/>])
      (?:
          [^>"']++
          | "(?:[^"<]++|<(?!/?[a-z][a-z0-9:-]*(?=[\s/>])|[!?]))*+"
          | '(?:[^'<]++|<(?!/?[a-z][a-z0-9:-]*(?=[\s/>])|[!?]))*+'
      )*+>
~isx
REGEX;
        $field = $this->replace($tags, $field);
        return $this->replace('~</?[a-z][a-z0-9:-]*(?=[\s/>])[^<>]*+>~i', $field);
    }

    /**
     * Replace matches with a space, failing instead of returning an empty value when PCRE gives up.
     *
     * @param string $pattern
     * @param string $field
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function replace(string $pattern, string $field): string
    {
        $result = preg_replace($pattern, ' ', $field);
        if ($result === null) {
            // Not Model\Exception: Cron\Process treats that class as a planned batch pause.
            throw new \Magento\Framework\Exception\LocalizedException(__(
                'Could not remove markup from a %1-byte value: %2. '
                . 'Shorten very long comments or script and style blocks in the product text.',
                strlen($field),
                preg_last_error_msg()
            ));
        }
        return $result;
    }
}
