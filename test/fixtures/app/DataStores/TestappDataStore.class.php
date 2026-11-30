<?php

use Taphra\DataStore;

/**
 * Calling this TestAppDataStore because AppDataStore belongs to
 * app/. This is to avoid naming collisions when apps intercommunicate.
 */
class TestappDataStore extends DataStore {
  
}
