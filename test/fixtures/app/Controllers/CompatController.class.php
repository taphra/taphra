<?php

/**
 * Controller used exclusively by the Phase -1 backwards compatibility battery.
 */
class CompatController extends TestappController {

    /**
     * Returns a plain string — no view rendering.
     */
    public function hello() {
        return 'Hello World';
    }

    /**
     * Sets a controller variable and renders a view.
     */
    public function withvar() {
        $this->greeting = 'hello_compat';
        $this->autoRender = true;
    }

    /**
     * Renders a view that embeds an element.
     */
    public function withelement() {
        $this->autoRender = true;
    }

    /**
     * Renders inside the compat layout.
     */
    public function withlayout() {
        $this->layout = 'compat';
        $this->autoRender = true;
    }
}
