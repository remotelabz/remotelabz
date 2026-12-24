import { toast } from 'react-toastify';
import Remotelabz from '../API';
import SVG from '../Display/SVG';
import React, { useState, useEffect } from 'react';

function WorkerConfig(props = {workers, nbWorkers}) { 
    const [form, setForm] = useState();
    const [nbWorkers, setNbWorkers] = useState(props.nbWorkers);
    const [workers, setWorkers] = useState(props.workers);
    const [nbNewWorker, setNbNewWorker] = useState(0);
    const [newFields, setNewFields] = useState([]);
    const [newWorkers, setNewWorkers] = useState();

    useEffect(()=> {
    refresh()
    }, [])

    useEffect(()=> {
        printNewWorkers()
    }, [newFields]);

    function addField() {
        let fields = newFields;
        if (fields.length != 0) {
            fields.sort();
            var i = fields[fields.length -1] +1;
        }
        else {
            var i =1;
        }
        
        setNewFields([...fields, i]);        
        setNbNewWorker(i);
    }

    function removeField(i) {
        const index = newFields.indexOf(i);
        if (index > -1) { 
           let fields =  [...newFields];
           fields.splice(index, 1); 
           setNewFields(fields);
           setNbNewWorker(nbNewWorker - 1);
        }
    }

    function printNewWorkers() {
        let elements = newFields.map((i)=> {
            return (<div id={`workerField${i}`} key={`workerField${i}`}>
                <div className='row' >
                    <label className='form-label'>New worker {i}</label>
                </div>
                <div className='row g-2'>
                    <div className='col-10'>
                        <input type='text' className='form-control mb-2' name='workers' defaultValue='' readOnly={false}/>
                    </div>
                    <div className='col-2'>
                        <button type='button' className='btn btn-danger' onClick={() => removeField(i)}><SVG name='clear' /></button>
                    </div>
                </div>
            </div>)
        });

        setNewWorkers(elements);
    }
    function deleteWorker(id) {
        Remotelabz.configWorker.delete(id).then(()=> {
            refresh();
        })
        .catch((error)=> {
            if (error.response.data.message.includes("is used by an instance")) {
                
                toast.error(error.response.data.message, {
                    autoClose: 10000,
                });
            }
        });
    }
    function changeAvailable(id, available) {
        Remotelabz.configWorker.update(id, { available: available })
        .then((result) => {
            const updated = result.data || {};
            const savedAvailable = updated.available === true || updated.available === 1 || updated.available === '1';
            if (Boolean(savedAvailable) !== Boolean(available)) {
                toast.error(available ? 'Worker could not be enabled.' : 'Worker could not be disabled.', {
                    autoClose: 10000,
                });
                refresh();
                return;
            }
            const msg = available ? 'Worker is enabled' : 'Worker is disabled';
            toast.success(msg, {});
            refresh();
        })
        .catch((error) => {
            // Ce bloc s'exécute si la promesse est rejetée (s'il y a une erreur)
            console.error("Erreur lors de la mise à jour du worker :", error);
            const message = error.response?.data?.message;
            toast.error(message || "Échec de la mise à jour du worker.", {
                autoClose: 10000,
            });
            refresh();
        });
    }
    
    function refresh() {
        Remotelabz.configWorker.all().then((result)=> {
            //console.log(result);
            setWorkers(result.data);
            setNbWorkers(result.data.length);
            let dbWorkers = result.data.sort((a,b)=>{return a.queueName.replace(/messages_worker/,"") - b.queueName.replace(/messages_worker/,"")});

            var list = dbWorkers.map((worker) => {
                return (
                    <div key={worker.id}>
                        <div className="row" >
                            <label for={`worker${worker.queueName.replace(/messages_worker/,"")}`} className='form-label'>Worker {worker.queueName.replace(/messages_worker/,"")}</label>
                        </div>
                        <div className='row g-2'>
                            <div className='col-10'>
                                <input type="text" id={worker.id} className="form-control mb-2" name="workers" defaultValue={worker.IPv4} readOnly={!worker.available}/>
                            </div>
                            <div className="col-2">
                                    {worker.available == true ? <button type="button" className='btn btn-warning me-2' 
                                    onClick={() => changeAvailable(worker.id, 0)} >Disable</button> : 
                                    <button type="button" className='btn btn-success me-2' onClick={() => changeAvailable(worker.id, 1)} >Enable</button>}
                                    <button type="button" className='btn btn-danger' onClick={() => deleteWorker(worker.id)}>Delete</button>
                                
                            </div>
                        </div>
                    </div>
                )
            })

            setForm(list);
            setNewWorkers([]);
        });
    }

    function handleSubmit(e) {
        e.preventDefault();
        let workerElements = [];
        let promises = [];
        for (let el of e.target.elements) {
            if (el.name == "workers") {
                workerElements.push(el);
            }
        }
        for(let workerElement of workerElements) {
            if (workerElement.id !== "") {
                promises.push(()=>Remotelabz.configWorker.update(workerElement.id, {"IPv4": workerElement.value}));
            }
            else {
                let exists = false;
                let workersToAdd = [...workers];
                 for (let i =0; i < workersToAdd.length; i++) {
                    if (workerElement.value == workersToAdd[i].IPv4) {
                        exists = true;
                    }
                }
                if (exists == false) {
                    promises.push(()=>Remotelabz.configWorker.new({"IPv4": workerElement.value}));
                    workersToAdd.push({"IPv4": workerElement.value});
                }
                else {
                    toast.error('Worker IP ' + workerElement.value +' already exists.', {
                        autoClose: 10000,
                    });
                }
            }
        }
        const requests = () => {
            promises.push(()=>{
                setNewFields([])
                refresh()
            });
            return promises.reduce((prev, promise) => {
                return prev
                  .then(promise)
                  .catch(err => {
                    console.warn('err', err.message);
                  });
              }, Promise.resolve());
        }
        requests();
    }

    return (
        <>
            
            <form onSubmit={handleSubmit}>
                {form}
                <div id="newWorkers">{newWorkers}</div>
                <button type="button" className='btn btn-info mt-2' onClick={addField}><SVG name="plus" /></button>
                <input type="submit" className='btn btn-success mt-2 ms-3' value="Submit"/>
            </form>
        </>
    )
}

export default WorkerConfig;