<?php
$root=dirname(__DIR__,2).'/storage/performance/Nora_ppc_perf_20261228/results/';
$left=json_decode(file_get_contents($root.'monthly_reference_analysis-dashboard_monthly-1-data.json'),true,512,JSON_THROW_ON_ERROR);
$right=json_decode(file_get_contents($root.'mixed_v2-dashboard_monthly-1-data.json'),true,512,JSON_THROW_ON_ERROR);
$differences=[];
$walk=function($a,$b,$path)use(&$walk,&$differences){
    if($a===$b)return;
    if(is_array($a)&&is_array($b)){
        if(array_keys($a)!==array_keys($b))$differences[]=['path'=>$path,'kind'=>'keys/order','before_keys'=>array_keys($a),'after_keys'=>array_keys($b)];
        foreach(array_unique(array_merge(array_keys($a),array_keys($b))) as $key){
            if(!array_key_exists($key,$a)||!array_key_exists($key,$b)){$differences[]=['path'=>$path.'.'.$key,'kind'=>'missing'];continue;}
            $walk($a[$key],$b[$key],$path.'.'.$key);
        }
    }else $differences[]=['path'=>$path,'kind'=>'value','before'=>$a,'after'=>$b];
};
$walk($left,$right,'root');
file_put_contents($root.'monthly-differences.json',json_encode($differences,JSON_PRETTY_PRINT));
$normalize=static function(array $data):array{
    // Only provenance records from an unordered GROUP BY are a set. Chart points,
    // headers, amounts, types, and every other array retain strict order/equality.
    foreach($data as &$month)foreach($month['order_variance'] as &$point){
        usort($point['comparison_sources'],static fn($a,$b)=>strcmp(json_encode($a,JSON_PRESERVE_ZERO_FRACTION),json_encode($b,JSON_PRESERVE_ZERO_FRACTION)));
    }
    return $data;
};
$before=json_decode(file_get_contents($root.'reference_v2-dashboard_monthly-1.json'),true);
$after=json_decode(file_get_contents($root.'final_v2-dashboard_monthly-1.json'),true);
$encode=static fn($data)=>json_encode($data,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
$anchored=hash('sha256',$encode($left))===$before['fingerprint']&&hash('sha256',$encode($right))===$after['fingerprint'];
$same=$normalize($left)===$normalize($right);
$concurrent=[];
foreach([1,2] as $iteration){
    $key='mixed_v3-dashboard_monthly-'.$iteration;
    $record=json_decode(file_get_contents($root.$key.'.json'),true,512,JSON_THROW_ON_ERROR);
    $data=json_decode(file_get_contents($root.$key.'-data.json'),true,512,JSON_THROW_ON_ERROR);
    $pass=$record['status']==='PASS'&&hash('sha256',$encode($data))===$record['fingerprint']&&$normalize($data)===$normalize($right);
    $concurrent[$key]=['status'=>$pass?'PASS':'FAIL','fingerprint'=>$record['fingerprint'],'identical_except_unordered_provenance'=>$pass];
}
$report=['status'=>$anchored&&$same&&!in_array('FAIL',array_column($concurrent,'status'),true)?'PASS':'FAIL','baseline_fingerprint'=>$before['fingerprint'],'final_fingerprint'=>$after['fingerprint'],'evidence_matches_recorded_fingerprints'=>$anchored,'identical_except_unordered_provenance'=>$same,'normalization_scope'=>'Only monthly order_variance[*].comparison_sources record order. All values and all other arrays compared strictly.','differences'=>$differences,'concurrent_results'=>$concurrent];
file_put_contents($root.'monthly-regression.json',json_encode($report,JSON_PRETTY_PRINT));
echo json_encode(['count'=>count($differences),'differences'=>array_slice($differences,0,40)],JSON_PRETTY_PRINT),PHP_EOL;
echo 'Monthly regression: ',$report['status'],PHP_EOL;
exit($report['status']==='PASS'?0:1);
