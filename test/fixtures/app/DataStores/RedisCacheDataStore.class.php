<?php

class RedisCacheDataStore extends TestappDataStore {
  var $connection = "redis_db";                 //Where does this object live? if many connections, one still needs to be specified.
  var $objectName = "";                         //Exact name of the object in the database
  var $dataDefinition = false;                  //Provide data schema if you don't want it to be automatically retrieved. if false, it won't be auto-retrieved by DataStore. If null, Taphra will try and retrieve it automatically

}
